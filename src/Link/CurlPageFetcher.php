<?php

declare(strict_types=1);

namespace Inferno\Link;

use Inferno\Media\GuardedHttp;
use Inferno\Webhook\HostResolver;
use Override;

/**
 * Web pages over HTTP(S) on the standard ports, with the same guards as the
 * image proxy. What is read is shown to readers, so addresses inside the
 * board's own network are never asked, not even where the image proxy may.
 *
 * Limits: the first 512 KB of a page, 8 seconds in all including redirects,
 * three redirects. Anything that is not a web page is not read at all.
 */
final readonly class CurlPageFetcher implements PageFetcher
{
    public const int MAX_BYTES = 524_288;
    private const float SECONDS = 8.0;
    private GuardedHttp $http;

    /**
     * @param list<string> $trustedAddresses
     */
    public function __construct(
        HostResolver $resolver,
        /** Tests only: any port, a certificate authority and addresses of their own. */
        bool $anyPort = false,
        ?string $caFile = null,
        array $trustedAddresses = [],
    ) {
        $this->http = new GuardedHttp($resolver, false, $anyPort, $caFile, $trustedAddresses);
    }

    #[Override]
    public function fetch(string $url): FetchedPage
    {
        $answer = $this->http->beginning($url, 'text/html,application/xhtml+xml', '~^(?:text/html|application/xhtml\+xml)\s*(?:;|$)~i', self::MAX_BYTES, 'InfernoForum-LinkPreview', self::SECONDS);
        return new FetchedPage($answer['url'], $answer['type'], $answer['body']);
    }
}
