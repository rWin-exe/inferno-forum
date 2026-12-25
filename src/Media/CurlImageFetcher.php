<?php

declare(strict_types=1);

namespace Inferno\Media;

use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Webhook\HostResolver;
use Override;

/**
 * Fetches images over HTTP(S) on the standard ports, guarded against being
 * turned against the board's own network (see GuardedHttp), and keeps only
 * answers that are images of a type the board shows.
 *
 * Limits: 10 MB per image, 5 seconds to connect, 10 seconds without data,
 * 20 seconds in all including redirects, three redirects.
 */
final readonly class CurlImageFetcher implements ImageFetcher
{
    public const int MAX_BYTES = 10 * 1024 * 1024;
    private GuardedHttp $http;

    /**
     * @param list<string> $trustedAddresses
     */
    public function __construct(
        HostResolver $resolver,
        #[FromConfig('images.allow_private_addresses')] bool $allowPrivate = false,
        /** Tests only: any port, a certificate authority and addresses of their own. */
        bool $anyPort = false,
        ?string $caFile = null,
        array $trustedAddresses = [],
    ) {
        $this->http = new GuardedHttp($resolver, $allowPrivate, $anyPort, $caFile, $trustedAddresses);
    }

    #[Override]
    public function fetch(string $url): RemoteImage
    {
        $body = $this->http->get($url, 'image/avif,image/webp,image/png,image/jpeg,image/gif;q=0.9,*/*;q=0.1', self::MAX_BYTES, 'InfernoForum-ImageProxy');
        $type = ImageType::sniff($body);
        if ($type === null) {
            throw new ImageProxyException('The site did not send a supported image.', 415);
        }
        if (!ImageType::reasonableSize($body)) {
            throw new ImageProxyException('The image has too many pixels.', 413);
        }
        return new RemoteImage($type, $body);
    }
}
