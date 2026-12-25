<?php

declare(strict_types=1);

namespace Inferno\Media;

use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Webhook\HostResolver;
use Override;

/**
 * oEmbed over HTTPS, with the same guards as the image proxy (public
 * addresses only, no environment proxy) and answers of at most 64 KB.
 */
final readonly class CurlOembedLookup implements OembedLookup
{
    public const int MAX_BYTES = 65_536;
    private GuardedHttp $http;

    /**
     * @param list<string> $trustedAddresses
     */
    public function __construct(
        HostResolver $resolver,
        #[FromConfig('images.allow_private_addresses')] bool $allowPrivate = false,
        bool $anyPort = false,
        ?string $caFile = null,
        array $trustedAddresses = [],
    ) {
        $this->http = new GuardedHttp($resolver, $allowPrivate, $anyPort, $caFile, $trustedAddresses);
    }

    #[Override]
    public function thumbnail(string $endpoint, string $pageUrl): ?string
    {
        $query = http_build_query(['url' => $pageUrl, 'width' => 640, 'format' => 'json'], '', '&', PHP_QUERY_RFC3986);
        try {
            $body = $this->http->get($endpoint . (str_contains($endpoint, '?') ? '&' : '?') . $query, 'application/json', self::MAX_BYTES, 'InfernoForum-ImageProxy');
        } catch (ImageProxyException) {
            return null;
        }
        $answer = json_decode($body, true);
        $thumbnail = is_array($answer) ? ($answer['thumbnail_url'] ?? null) : null;
        return is_string($thumbnail) && $thumbnail !== '' ? $thumbnail : null;
    }
}
