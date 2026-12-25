<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Time\Duration;

/**
 * The threads with the most replies and reactions in the last day, week or
 * month, as NodeBB lists popular topics. A reply counts as much as two
 * reactions: it takes more than a click. The board-wide ranking is kept for
 * a quarter of an hour; each visitor's list is filtered from it, so it never
 * names a thread they may not see, nor one the team has sunk.
 */
final readonly class PopularThreads
{
    /** Seconds each period looks back. */
    public const array PERIODS = ['day' => 86_400, 'week' => 604_800, 'month' => 2_592_000];

    public const string DEFAULT_PERIOD = 'week';

    /** Threads kept per period: enough for 20 pages after filtering in most boards. */
    private const int KEEP = 600;

    private const int REPLY_WEIGHT = 2;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Cache $cache,
    ) {
    }

    public static function period(string $value): string
    {
        return isset(self::PERIODS[$value]) ? $value : self::DEFAULT_PERIOD;
    }

    /**
     * Thread id => [replies, reactions] in the period, most popular first
     * (ties: the newer thread first). Only visible replies to visible threads
     * and reactions to visible posts count; threads that are hidden later are
     * left out when the list is shown.
     *
     * @return array<int, array{int, int}>
     */
    public function ranking(string $period): array
    {
        $period = self::period($period);
        /** @var array<int, array{int, int}> */
        return $this->cache->remember('popular_threads.' . $period, Duration::fromMinutes(15), function () use ($period): array {
            $now = $this->clock->timestamp();
            $since = $now - self::PERIODS[$period];
            $counts = [];
            // Only threads whose last post is that recent can have replies in the period, and the
            // (thread, date) index counts each one's. Both ends of every range are given: SQLite then
            // reads the date indexes instead of every row (300,000 threads: 950 ms -> 22 ms a day).
            foreach ($this->db->select(
                "SELECT p.thread_id, COUNT(*) AS n FROM threads t
                 INNER JOIN posts p ON p.thread_id = t.id AND p.created_at >= ? AND p.created_at <= ?
                 WHERE t.last_post_at >= ? AND t.state = 'visible' AND p.state = 'visible' AND p.position > 0
                 GROUP BY p.thread_id",
                [$since, $now, $since],
            ) as $row) {
                $counts[(int) $row['thread_id']] = [(int) $row['n'], 0];
            }
            // Reactions may come to old posts, so they are read by their own date.
            foreach ($this->db->select(
                "SELECT p.thread_id, COUNT(*) AS n FROM post_reactions r INNER JOIN posts p ON p.id = r.post_id
                 WHERE r.created_at >= ? AND r.created_at <= ? AND p.state = 'visible'
                 GROUP BY p.thread_id",
                [$since, $now],
            ) as $row) {
                $id = (int) $row['thread_id'];
                $counts[$id] = [$counts[$id][0] ?? 0, (int) $row['n']];
            }
            uksort($counts, static function (int $a, int $b) use ($counts): int {
                $score = static fn (int $id): int => $counts[$id][0] * self::REPLY_WEIGHT + $counts[$id][1];
                return [$score($b), $b] <=> [$score($a), $a];
            });
            return array_slice($counts, 0, self::KEEP, true);
        });
    }
}
