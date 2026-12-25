<?php

declare(strict_types=1);

namespace Inferno\Media;

use Inferno\Cache\Cache;
use Inferno\Push\Base64Url;
use Inferno\Routing\Router;
use Inferno\Security\IpAddress;
use Inferno\Security\Keyring;
use Inferno\Security\RateLimiter;
use Time\Duration;

/**
 * The preview frame of a video on YouTube, Vimeo or a PeerTube server, served
 * by the board through the image proxy, so readers see what a video is before
 * they agree to load its player, and their browsers contact the video site
 * only then.
 *
 * YouTube's frame has an address made from the video's id. Vimeo and PeerTube
 * name theirs when asked through oEmbed; the board asks once and remembers
 * the answer for a week (a missing one for six hours). Asking counts like
 * fetching a new image towards the visitor's limit. Only addresses the board
 * signed when it showed a message are served, and only while it offers the
 * site's player.
 */
final readonly class VideoPosters
{
    public const string VIMEO_OEMBED = 'https://vimeo.com/api/oembed.json';
    /** Where Vimeo keeps its preview frames; an answer naming another host is not used. */
    private const string VIMEO_IMAGES = 'i.vimeocdn.com';

    public function __construct(
        private Keyring $keyring,
        private Router $router,
        private OembedLookup $oembed,
        private Cache $cache,
        private RateLimiter $limiter,
        private EmbedSites $sites,
    ) {
    }

    /** The board's address of a video's preview frame, or null for media without one. */
    public function url(string $provider, string $id): ?string
    {
        if (!self::valid($provider, $id)) {
            return null;
        }
        return $this->router->url('asset.video-poster', ['provider' => $provider, 'id' => self::token($provider, $id)], ['s' => $this->sign($provider, $id)]);
    }

    /** The video an address names, or null when the board did not sign it or no longer offers the site. */
    public function verified(string $provider, string $token, string $signature): ?string
    {
        $id = match ($provider) {
            'peertube' => Base64Url::decode($token) ?? '',
            'vimeo' => str_replace('-', '/', $token),
            default => $token,
        };
        return self::valid($provider, $id) && $signature !== '' && hash_equals($this->sign($provider, $id), $signature) && $this->sites->offers($provider, $id) ? $id : null;
    }

    /**
     * Where the frame is on the video site, or null when the site names none.
     *
     * @throws ImageProxyException when the visitor has made the board fetch too much
     */
    public function source(string $provider, string $id, string $clientIp): ?string
    {
        if (!self::valid($provider, $id)) {
            return null;
        }
        if ($provider === 'youtube') {
            return "https://i.ytimg.com/vi/{$id}/hqdefault.jpg";
        }
        [$host, $video] = $provider === 'peertube' ? explode('/', $id, 2) + ['', ''] : ['vimeo.com', $id];
        $key = $provider === 'peertube' ? 'video_poster.peertube.' . hash('xxh128', $id) : "video_poster.vimeo.{$id}";
        $known = $this->cache->get($key);
        if (is_string($known)) {
            return $known !== '' ? $known : null;
        }
        $wait = $this->limiter->hit(RateLimiter::bucket('image-proxy', IpAddress::subnet($clientIp)), ImageProxy::FETCHES_PER_WINDOW, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new ImageProxyException('Too many new images.', 429, max(1, $wait->seconds));
        }
        $frame = $provider === 'peertube'
            ? $this->oembed->thumbnail("https://{$host}/services/oembed", "https://{$host}/videos/watch/{$video}")
            : $this->oembed->thumbnail(self::VIMEO_OEMBED, "https://vimeo.com/{$video}");
        $frame = $frame !== null && self::onHost($frame, $provider === 'peertube' ? $host : self::VIMEO_IMAGES) ? $frame : null;
        $this->cache->set($key, $frame ?? '', $frame !== null ? Duration::fromHours(24 * 7) : Duration::fromHours(6));
        return $frame;
    }

    private static function valid(string $provider, string $id): bool
    {
        return match ($provider) {
            'youtube' => preg_match('/^[A-Za-z0-9_-]{11}$/', $id) === 1,
            'vimeo' => preg_match('~^\d{1,12}(?:/[0-9a-f]{6,20})?$~D', $id) === 1,
            'peertube' => preg_match('~^[a-z0-9.\-]{4,100}/[A-Za-z0-9\-]{20,36}$~D', $id) === 1,
            default => false,
        };
    }

    /** The video's id as one part of an address. */
    private static function token(string $provider, string $id): string
    {
        return match ($provider) {
            'peertube' => Base64Url::encode($id),
            'vimeo' => str_replace('/', '-', $id),
            default => $id,
        };
    }

    private static function onHost(string $url, string $host): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && strtolower($parts['host'] ?? '') === $host
            && !isset($parts['port']) && !isset($parts['user']) && !isset($parts['pass']);
    }

    private function sign(string $provider, string $id): string
    {
        return substr(Base64Url::encode($this->keyring->mac('video-poster', $provider . ':' . $id)), 0, 22);
    }
}
