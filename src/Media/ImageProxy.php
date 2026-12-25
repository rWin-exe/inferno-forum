<?php

declare(strict_types=1);

namespace Inferno\Media;

use Inferno\Push\Base64Url;
use Inferno\Routing\Router;
use Inferno\Security\IpAddress;
use Inferno\Security\Keyring;
use Inferno\Security\RateLimiter;
use Time\Duration;

/**
 * Serves images that members embed from other sites from the board itself,
 * so that readers' browsers never contact those sites: no IP address,
 * cookie or referrer reaches them, and images on plain HTTP or behind
 * hot-link protection keep working.
 *
 * Only addresses the formatter signed can be fetched, so the proxy is no
 * open relay. Each visitor (an IPv4 address or an IPv6 /64) may make the
 * board fetch 120 new images in ten minutes; images from the cache do not
 * count.
 */
final readonly class ImageProxy
{
    public const int FETCHES_PER_WINDOW = 120;
    private const int MAX_ENCODED = 4096;

    public function __construct(
        private Keyring $keyring,
        private ImageFetcher $fetcher,
        private ImageProxyCache $cache,
        private RateLimiter $limiter,
        private Router $router,
    ) {
    }

    /** The board's address for an image of another site. */
    public function url(string $imageUrl): string
    {
        return $this->router->url('asset.image-proxy', [], ['u' => Base64Url::encode($imageUrl), 's' => $this->sign($imageUrl)]);
    }

    /** The image address in a proxy request, if the board signed it. */
    public function verify(string $encoded, string $signature): ?string
    {
        if ($encoded === '' || $signature === '' || strlen($encoded) > self::MAX_ENCODED) {
            return null;
        }
        $url = Base64Url::decode($encoded);
        if ($url === null || !hash_equals($this->sign($url), $signature)) {
            return null;
        }
        return $url;
    }

    /**
     * The image, from the cache or fetched now. While one request fetches
     * an address, others for it wait and then share the result.
     *
     * @return array{type: string, size: int, etag: string, file: string, fetched_at: int}
     * @throws ImageProxyException
     */
    public function image(string $url, string $clientIp): array
    {
        $cached = $this->cache->find($url);
        if ($cached !== null && $this->cache->isFresh($cached)) {
            return $this->served($cached);
        }
        $lock = $this->cache->lock($url);
        try {
            $cached = $this->cache->find($url);
            if ($cached !== null && $this->cache->isFresh($cached)) {
                return $this->served($cached);
            }
            $stale = $cached !== null && $cached['type'] !== null ? $cached : null;

            $wait = $this->limiter->hit(RateLimiter::bucket('image-proxy', IpAddress::subnet($clientIp)), self::FETCHES_PER_WINDOW, Duration::fromMinutes(10));
            if ($wait !== null) {
                return $stale !== null ? $this->served($stale) : throw new ImageProxyException('Too many new images.', 429, max(1, $wait->seconds));
            }
            $slot = $this->cache->slot();
            if ($slot === null) {
                return $stale !== null ? $this->served($stale) : throw new ImageProxyException('The image proxy is busy.', 503, 5);
            }
            try {
                $image = $this->fetcher->fetch($url);
            } catch (ImageProxyException $e) {
                $this->cache->storeFailure($url, $e->status);
                return $stale !== null ? $this->served($stale) : throw $e;
            } finally {
                fclose($slot);
            }
            return $this->served($this->cache->store($url, $image));
        } finally {
            if ($lock !== null) {
                fclose($lock);
            }
        }
    }

    /**
     * @param array{type: ?string, status: int, fetched_at: int, size: int, etag: string, file: string} $entry
     * @return array{type: string, size: int, etag: string, file: string, fetched_at: int}
     */
    private function served(array $entry): array
    {
        if ($entry['type'] === null) {
            throw new ImageProxyException('The image is not available.', $entry['status'] >= 400 ? $entry['status'] : 404);
        }
        return ['type' => $entry['type'], 'size' => $entry['size'], 'etag' => $entry['etag'], 'file' => $entry['file'], 'fetched_at' => $entry['fetched_at']];
    }

    private function sign(string $url): string
    {
        return substr(Base64Url::encode($this->keyring->mac('image', $url)), 0, 22);
    }
}
