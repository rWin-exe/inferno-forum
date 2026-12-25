<?php

declare(strict_types=1);

namespace Inferno\Search;

final readonly class SearchQuery
{
    /**
     * @param list<int> $nodeIds forums the visitor may search
     */
    public function __construct(
        public string $keywords,
        public array $nodeIds,
        public int $authorId = 0,
        public SearchScope $scope = SearchScope::Posts,
        public SearchOrder $order = SearchOrder::Relevance,
        public int $page = 1,
        public int $perPage = 20,
        public int $newerThan = 0,
        /** Only the posts of this thread (0: anywhere). */
        public int $threadId = 0,
    ) {
    }

    /**
     * Terms extracted from the keywords: words (letters/digits) and quoted
     * phrases; a leading "-" excludes a term.
     *
     * @return list<array{text: string, phrase: bool, exclude: bool}>
     */
    public function terms(): array
    {
        preg_match_all('/(-?)"([^"]+)"|(-?)([\p{L}\p{N}_]+)/u', mb_substr($this->keywords, 0, 200), $matches, PREG_SET_ORDER);
        $terms = [];
        foreach ($matches as $m) {
            if (($m[2] ?? '') !== '') {
                $words = preg_split('/[^\p{L}\p{N}_]+/u', $m[2], -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if ($words !== []) {
                    $terms[] = ['text' => implode(' ', $words), 'phrase' => count($words) > 1, 'exclude' => ($m[1] ?? '') === '-'];
                }
            } elseif (($m[4] ?? '') !== '') {
                $terms[] = ['text' => $m[4], 'phrase' => false, 'exclude' => ($m[3] ?? '') === '-'];
            }
        }
        return array_slice($terms, 0, 12);
    }
}
