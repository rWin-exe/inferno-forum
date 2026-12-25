<?php

declare(strict_types=1);

namespace Inferno\Website;

/** A page as the board found it: worth a thread of its own. */
final readonly class WebsitePage
{
    /** @param list<string> $addresses the one it calls its own first */
    public function __construct(
        public array $addresses,
        public string $title,
        public string $description,
    ) {
    }
}
