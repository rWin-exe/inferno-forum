<?php

declare(strict_types=1);

namespace Inferno\Website;

/** Why a page got no thread, told to administrators in words of their language. */
final readonly class WebsiteProblem
{
    /** @param array<string, string> $details */
    public function __construct(
        /** The end of the phrase "websites.problem_…". */
        public string $kind,
        public array $details = [],
        /** The page it was about. */
        public string $url = '',
        public int $at = 0,
    ) {
    }
}
