<?php

declare(strict_types=1);

namespace Inferno\Search;

final readonly class SearchResults
{
    /**
     * @param list<SearchHit> $hits
     * @param list<string> $highlight plain words to highlight in snippets
     */
    public function __construct(
        public array $hits,
        public int $total,
        public array $highlight,
        public bool $capped,
    ) {
    }
}
