<?php

declare(strict_types=1);

namespace Inferno\Link;

/** The beginning of a web page, and where it was found after redirects. */
final readonly class FetchedPage
{
    public function __construct(
        public string $url,
        /** The Content-Type header as the site sent it. */
        public string $contentType,
        public string $html,
    ) {
    }
}
