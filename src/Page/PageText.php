<?php

declare(strict_types=1);

namespace Inferno\Page;

/** A page's title and Markdown in one language, with the HTML rendered from it. */
final readonly class PageText
{
    public function __construct(
        public string $locale,
        public string $title,
        public string $body,
        public string $bodyHtml,
        public int $renderVersion,
        public int $updatedAt,
    ) {
    }
}
