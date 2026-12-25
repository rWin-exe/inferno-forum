<?php

declare(strict_types=1);

namespace Inferno\Search;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Forum\Thread;
use Time\Duration;

/**
 * Threads whose titles share enough words with a given title. Shown while a
 * new thread is written, so that a question asked before is found first, and
 * below a thread as further reading.
 *
 * The full-text index finds candidates whose titles contain any of the
 * words; how many words each title shares is then counted here, so every
 * database engine applies the same rule. Below a thread the list is kept
 * in the cache for a while; each thread in it is checked again when shown.
 */
final readonly class SimilarThreads
{
    public const int LIMIT = 5;
    /** A shorter title says too little to compare. */
    public const int MIN_TITLE_LENGTH = 8;
    private const int MAX_TERMS = 12;
    private const int MIN_TERM_LENGTH = 3;
    /** A shorter word only matches itself; a longer one also matches longer words it begins ("install", "installation"). */
    private const int MIN_PREFIX_LENGTH = 4;
    private const int CANDIDATES = 100;

    /** Words that say nothing about a topic, in the languages the board ships with. */
    private const array STOP_WORDS = [
        // English
        'about', 'after', 'again', 'all', 'also', 'and', 'any', 'anyone', 'are', 'been', 'before', 'being', 'but', 'can',
        'cannot', 'could', 'did', 'does', 'doing', 'done', 'for', 'from', 'get', 'gets', 'got', 'had', 'has', 'have', 'help',
        'her', 'here', 'him', 'his', 'how', 'into', 'its', 'just', 'more', 'most', 'need', 'not', 'now', 'one', 'only',
        'other', 'our', 'out', 'please', 'question', 'she', 'should', 'some', 'such', 'than', 'thanks', 'that', 'the',
        'their', 'them', 'then', 'there', 'these', 'they', 'this', 'those', 'too', 'use', 'using', 'very', 'want', 'was',
        'way', 'were', 'what', 'when', 'where', 'which', 'who', 'why', 'will', 'with', 'without', 'would', 'you', 'your',
        // German
        'aber', 'alle', 'alles', 'als', 'auch', 'auf', 'aus', 'bei', 'beim', 'bin', 'bist', 'bitte', 'brauche', 'danke',
        'dann', 'das', 'dass', 'dem', 'den', 'denn', 'der', 'des', 'dich', 'die', 'dir', 'doch', 'dort', 'durch', 'ein',
        'eine', 'einem', 'einen', 'einer', 'eines', 'etwas', 'euch', 'frage', 'fragen', 'für', 'gegen', 'geht', 'gibt',
        'habe', 'haben', 'hat', 'hier', 'hilfe', 'ich', 'ihm', 'ihn', 'ihr', 'ins', 'ist', 'jemand', 'kann', 'kein',
        'keine', 'können', 'mal', 'man', 'mein', 'meine', 'meinem', 'meinen', 'meiner', 'mich', 'mir', 'mit', 'muss',
        'nach', 'nicht', 'noch', 'nur', 'oder', 'ohne', 'schon', 'sehr', 'sein', 'seid', 'sich', 'sie', 'sind', 'soll',
        'über', 'und', 'uns', 'unter', 'vom', 'von', 'vor', 'war', 'waren', 'was', 'weil', 'welche', 'welcher', 'welches',
        'wenn', 'wer', 'werden', 'wie', 'will', 'wir', 'wird', 'zum', 'zur',
    ];

    public function __construct(private Connection $db, private Cache $cache)
    {
    }

    /**
     * Further reading below a thread.
     *
     * @param list<int> $nodeIds forums the visitor may read
     * @return list<Thread>
     */
    public function forThread(Thread $thread, array $nodeIds): array
    {
        if ($nodeIds === []) {
            return [];
        }
        sort($nodeIds);
        $ids = $this->cache->remember(
            'similar.' . $thread->id . '.' . hash('xxh128', implode(',', $nodeIds)),
            Duration::fromMinutes(10),
            fn (): array => array_map(static fn (Thread $t): int => $t->id, $this->find($thread->title, $nodeIds, $thread->nodeId, $thread->id)),
        );
        if ($ids === []) {
            return [];
        }
        $threads = [];
        foreach ($this->db->select("SELECT * FROM threads WHERE id IN (?) AND state = 'visible' AND node_id IN (?)", [$ids, $nodeIds]) as $row) {
            $threads[(int) $row['id']] = Thread::fromRow($row);
        }
        return array_values(array_filter(array_map(static fn (int $id): ?Thread => $threads[$id] ?? null, $ids)));
    }

    /**
     * The words of a title worth comparing: lower case, without stop words
     * and very short words, each once.
     *
     * @return list<string>
     */
    public static function terms(string $title): array
    {
        if (mb_strlen(trim($title)) < self::MIN_TITLE_LENGTH) {
            return [];
        }
        $terms = [];
        foreach (self::words($title) as $word) {
            if (mb_strlen($word) >= self::MIN_TERM_LENGTH && !in_array($word, self::STOP_WORDS, true)) {
                $terms[$word] = true;
            }
        }
        $terms = array_slice(array_keys($terms), 0, self::MAX_TERMS);
        // One word alone matches too much to be a suggestion.
        return count($terms) < 2 ? [] : array_map(strval(...), $terms);
    }

    /**
     * Visible threads in the given forums whose titles share at least half
     * of the title's words (both, for two words), most shared words first,
     * then those in the preferred forum, then the busiest.
     *
     * @param list<int> $nodeIds forums the visitor may read
     * @return list<Thread>
     */
    public function find(string $title, array $nodeIds, int $preferNodeId = 0, int $excludeThreadId = 0): array
    {
        $terms = self::terms($title);
        if ($terms === [] || $nodeIds === []) {
            return [];
        }
        $ids = array_values(array_unique(match ($this->db->driver()) {
            'sqlite' => $this->sqlite($terms, $nodeIds, $excludeThreadId),
            'mysql' => $this->mysql($terms, $nodeIds, $excludeThreadId),
            'pgsql' => $this->pgsql($terms, $nodeIds, $excludeThreadId),
            default => throw new \LogicException('Unsupported database driver.'),
        }));
        if ($ids === []) {
            return [];
        }

        $needed = max(2, (int) ceil(count($terms) / 2));
        $scored = [];
        $rows = $this->db->select("SELECT * FROM threads WHERE id IN (?) AND state = 'visible' AND node_id IN (?)", [$ids, $nodeIds]);
        foreach ($rows as $row) {
            $thread = Thread::fromRow($row);
            $shared = self::shared($terms, $thread->title);
            if ($shared >= $needed && $thread->id !== $excludeThreadId) {
                $scored[] = ['thread' => $thread, 'shared' => $shared];
            }
        }
        usort($scored, static fn (array $a, array $b): int => [$b['shared'], (int) ($a['thread']->nodeId !== $preferNodeId), $b['thread']->replyCount, $b['thread']->lastPostAt, $b['thread']->id]
            <=> [$a['shared'], (int) ($b['thread']->nodeId !== $preferNodeId), $a['thread']->replyCount, $a['thread']->lastPostAt, $a['thread']->id]);

        return array_map(static fn (array $s): Thread => $s['thread'], array_slice($scored, 0, self::LIMIT));
    }

    /**
     * How many of the terms the title contains, as a word or the start of one.
     *
     * @param list<string> $terms
     */
    public static function shared(array $terms, string $title): int
    {
        $words = self::words($title);
        $count = 0;
        foreach ($terms as $term) {
            $prefix = mb_strlen($term) >= self::MIN_PREFIX_LENGTH;
            if (array_any($words, static fn (string $word): bool => $word === $term || ($prefix && str_starts_with($word, $term)))) {
                $count++;
            }
        }
        return $count;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(mb_substr($text, 0, 150)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /**
     * Candidates whose title holds any of the terms, best matches first.
     * Terms are letters and digits only, so they cannot carry query syntax.
     *
     * @param list<string> $terms
     * @param list<int> $nodeIds
     * @return list<int>
     */
    private function sqlite(array $terms, array $nodeIds, int $excludeThreadId): array
    {
        $expression = 'title : (' . implode(' OR ', array_map(static fn (string $t): string => '"' . $t . '"*', $terms)) . ')';
        return $this->db->ints(
            "SELECT s.thread_id FROM search_fts INNER JOIN search_index s ON s.id = search_fts.rowid
             WHERE search_fts MATCH ? AND s.title <> '' AND s.node_id IN (?) AND s.thread_id <> ?
             ORDER BY bm25(search_fts, 8.0, 1.0) LIMIT " . self::CANDIDATES,
            [$expression, $nodeIds, $excludeThreadId],
        );
    }

    /**
     * @param list<string> $terms
     * @param list<int> $nodeIds
     * @return list<int>
     */
    private function mysql(array $terms, array $nodeIds, int $excludeThreadId): array
    {
        $expression = implode(' ', array_map(static fn (string $t): string => $t . '*', $terms));
        return $this->db->ints(
            "SELECT s.thread_id FROM search_index s
             WHERE MATCH(s.title) AGAINST (? IN BOOLEAN MODE) AND s.title <> '' AND s.node_id IN (?) AND s.thread_id <> ?
             ORDER BY MATCH(s.title) AGAINST (? IN BOOLEAN MODE) DESC LIMIT " . self::CANDIDATES,
            [$expression, $nodeIds, $excludeThreadId, $expression],
        );
    }

    /**
     * @param list<string> $terms
     * @param list<int> $nodeIds
     * @return list<int>
     */
    private function pgsql(array $terms, array $nodeIds, int $excludeThreadId): array
    {
        $query = implode(' | ', array_map(static fn (string $t): string => $t . ':*', $terms));
        // Matches the partial index on title words, which holds first posts only.
        return $this->db->ints(
            "SELECT s.thread_id FROM search_index s
             WHERE to_tsvector('simple', s.title) @@ to_tsquery('simple', ?) AND s.title <> '' AND s.node_id IN (?) AND s.thread_id <> ?
             ORDER BY ts_rank(to_tsvector('simple', s.title), to_tsquery('simple', ?)) DESC LIMIT " . self::CANDIDATES,
            [$query, $nodeIds, $excludeThreadId, $query],
        );
    }
}
