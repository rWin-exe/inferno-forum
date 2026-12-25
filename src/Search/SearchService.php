<?php

declare(strict_types=1);

namespace Inferno\Search;

use Inferno\Database\Connection;
use Inferno\Formatter\PlainText;
use Inferno\User\UserRepository;
use Inferno\User\UserSummary;

/**
 * Full-text search over the search index using the engine's native
 * full-text capabilities. User input is never interpolated as engine
 * syntax: it is tokenised and rebuilt into a safe query expression.
 */
final class SearchService
{
    /** Results beyond this many are not counted or paginated (cost bound). */
    public const int MAX_RESULTS = 500;

    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
    ) {
    }

    public function search(SearchQuery $query): SearchResults
    {
        $terms = $query->terms();
        $positive = array_values(array_filter($terms, static fn (array $t): bool => !$t['exclude']));
        if ($positive === [] || $query->nodeIds === []) {
            return new SearchResults([], 0, [], false);
        }

        $titles = $query->scope === SearchScope::Titles;
        [$match, $matchParams, $score, $scoreParams, $from] = match ($this->db->driver()) {
            'sqlite' => $this->sqlite($terms, $titles),
            'mysql' => $this->mysql($terms, $titles),
            'pgsql' => $this->pgsql($terms, $titles),
            default => throw new \LogicException('Unsupported database driver.'),
        };

        $where = [$match, 's.node_id IN (?)'];
        $params = [...$matchParams, $query->nodeIds];
        if ($query->authorId > 0) {
            $where[] = 's.user_id = ?';
            $params[] = $query->authorId;
        }
        if ($query->threadId > 0) {
            $where[] = 's.thread_id = ?';
            $params[] = $query->threadId;
        }
        if ($query->scope !== SearchScope::Posts) {
            // Only the first post of a thread carries its title.
            $where[] = "s.title <> ''";
        }
        if ($query->newerThan > 0) {
            $where[] = 's.created_at >= ?';
            $params[] = $query->newerThan;
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) $this->db->scalar(
            "SELECT COUNT(*) FROM (SELECT 1 FROM {$from} WHERE {$whereSql} LIMIT " . self::MAX_RESULTS . ') capped',
            $params,
        );
        if ($total === 0) {
            return new SearchResults([], 0, array_column($positive, 'text'), false);
        }

        $offset = ($query->page - 1) * $query->perPage;
        if ($offset >= self::MAX_RESULTS) {
            return new SearchResults([], $total, array_column($positive, 'text'), true);
        }
        $order = $query->order === SearchOrder::Newest ? 's.created_at DESC' : "{$score}, s.created_at DESC";
        $rows = $this->db->select(
            // Without the texts: databases sort whole rows, and the results show the posts themselves.
            "SELECT s.content_id, s.thread_id, s.node_id, s.user_id, s.title, s.created_at
             FROM {$from} WHERE {$whereSql} ORDER BY {$order} LIMIT ? OFFSET ?",
            // Placeholder order follows the SQL text: WHERE, then ORDER BY (score), then LIMIT/OFFSET.
            [...$params, ...($query->order === SearchOrder::Newest ? [] : $scoreParams), $query->perPage, $offset],
        );

        $threadTitles = $rows === [] ? [] : $this->db->pairs(
            'SELECT id, title FROM threads WHERE id IN (?)',
            [array_values(array_unique(array_map(static fn (array $r): int => (int) $r['thread_id'], $rows)))],
        );
        $authors = $this->users->summaries(array_map(static fn (array $r): int => (int) $r['user_id'], $rows));
        // Snippets show the post's own words: never what a spoiler hides, never text it quotes.
        $messages = [];
        if ($rows !== []) {
            foreach ($this->db->select('SELECT id, message_html FROM posts WHERE id IN (?)', [array_map(static fn (array $r): int => (int) $r['content_id'], $rows)]) as $post) {
                $messages[(int) $post['id']] = PlainText::forExcerpt((string) $post['message_html']);
            }
        }

        $hits = array_map(static fn (array $r): SearchHit => new SearchHit(
            postId: (int) $r['content_id'],
            threadId: (int) $r['thread_id'],
            nodeId: (int) $r['node_id'],
            threadTitle: (string) ($threadTitles[(int) $r['thread_id']] ?? $r['title']),
            body: $messages[(int) $r['content_id']] ?? '',
            createdAt: (int) $r['created_at'],
            author: $authors[(int) $r['user_id']] ?? UserSummary::guest('?'),
            isFirstPost: (string) $r['title'] !== '',
        ), $rows);

        return new SearchResults($hits, $total, array_column($positive, 'text'), $total >= self::MAX_RESULTS);
    }

    /**
     * @param list<array{text: string, phrase: bool, exclude: bool}> $terms
     * @return array{0: string, 1: list<mixed>, 2: string, 3: list<mixed>, 4: string}
     */
    private function sqlite(array $terms, bool $titles): array
    {
        $parts = [];
        $exclusions = [];
        foreach ($terms as $term) {
            $quoted = '"' . str_replace('"', '""', $term['text']) . '"' . ($term['phrase'] ? '' : '*');
            if ($term['exclude']) {
                $exclusions[] = $quoted;
            } else {
                $parts[] = $quoted;
            }
        }
        $expression = implode(' AND ', $parts) . ($exclusions !== [] ? ' NOT (' . implode(' OR ', $exclusions) . ')' : '');

        return [
            'search_fts MATCH ?',
            [$titles ? "{title} : ({$expression})" : $expression],
            'bm25(search_fts, 8.0, 1.0)',
            [],
            'search_fts INNER JOIN search_index s ON s.id = search_fts.rowid',
        ];
    }

    /**
     * @param list<array{text: string, phrase: bool, exclude: bool}> $terms
     * @return array{0: string, 1: list<mixed>, 2: string, 3: list<mixed>, 4: string}
     */
    private function mysql(array $terms, bool $titles): array
    {
        $parts = [];
        foreach ($terms as $term) {
            $text = str_replace(['"', '+', '-', '*', '(', ')', '<', '>', '~', '@'], ' ', $term['text']);
            $parts[] = ($term['exclude'] ? '-' : '+') . ($term['phrase'] ? '"' . trim($text) . '"' : trim($text) . '*');
        }
        $expression = implode(' ', $parts);
        $columns = $titles ? 's.title' : 's.title, s.body';

        return [
            "MATCH({$columns}) AGAINST (? IN BOOLEAN MODE)",
            [$expression],
            "MATCH({$columns}) AGAINST (? IN BOOLEAN MODE) DESC",
            [$expression],
            'search_index s',
        ];
    }

    /**
     * @param list<array{text: string, phrase: bool, exclude: bool}> $terms
     * @return array{0: string, 1: list<mixed>, 2: string, 3: list<mixed>, 4: string}
     */
    private function pgsql(array $terms, bool $titles): array
    {
        $parts = [];
        foreach ($terms as $term) {
            $words = preg_split('/\s+/u', mb_strtolower($term['text']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $words = array_map(static fn (string $w): string => preg_replace('/[^\p{L}\p{N}_]/u', '', $w) ?? '', $words);
            $words = array_values(array_filter($words, static fn (string $w): bool => $w !== ''));
            if ($words === []) {
                continue;
            }
            $expression = $term['phrase'] ? '(' . implode(' <-> ', $words) . ')' : $words[0] . ':*';
            $parts[] = ($term['exclude'] ? '!' : '') . $expression;
        }
        $tsquery = implode(' & ', $parts);
        // Written as in the index of the titles (search_index_title_idx).
        $words = $titles ? "to_tsvector('simple', s.title)" : 's.tsv';

        return [
            "{$words} @@ to_tsquery('simple', ?)",
            [$tsquery],
            "ts_rank_cd({$words}, to_tsquery('simple', ?)) DESC",
            [$tsquery],
            'search_index s',
        ];
    }
}
