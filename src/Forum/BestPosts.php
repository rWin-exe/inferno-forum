<?php

declare(strict_types=1);

namespace Inferno\Forum;

use DateTimeImmutable;
use DateTimeZone;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\User\IgnoreService;
use Time\Duration;

/**
 * The posts of a time that readers valued most: by their reactions and
 * helpful votes together, as the highlights of a thread. The time is recent
 * (a week, a month, a year), everything, or one calendar year, so that an old
 * board can look back. The board-wide ranking holds only post ids and is kept
 * for a while; each visitor's list is filtered from it when it is shown, so it
 * never holds a post they may not see, one of a member they ignore, or one of
 * a thread the team has sunk.
 */
final readonly class BestPosts
{
    /** Seconds each recent period looks back; 0 for everything. */
    public const array PERIODS = ['week' => 604_800, 'month' => 2_592_000, 'year' => 31_536_000, 'ever' => 0];

    public const string DEFAULT_PERIOD = 'month';

    /** Posts kept per period: enough for 20 pages after filtering in most boards. */
    private const int KEEP = 600;

    /**
     * Posts read from each of the two indexes before both are added up. One
     * that is among neither has less than a thousand others in reactions and
     * in helpful votes, so only the far end of the ranking could miss it.
     */
    private const int CANDIDATES = 1_000;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Cache $cache,
        private PostRepository $posts,
        private IgnoreService $ignores,
    ) {
    }

    /** A period as asked for in an address: one of PERIODS or one of the board's years. */
    public function period(string $value): string
    {
        return isset(self::PERIODS[$value]) || in_array($value, array_map(strval(...), $this->years()), true) ? $value : self::DEFAULT_PERIOD;
    }

    /**
     * The calendar years the board has posts from, the newest first; none
     * while it is in its first year.
     *
     * @return list<int>
     */
    public function years(): array
    {
        $current = (int) gmdate('Y', $this->clock->timestamp());
        $first = $this->cache->remember('best_posts.first', Duration::fromHours(24), fn (): int => (int) $this->db->scalar(
            // Posts dated before 1990 came with an import that had no better date.
            "SELECT MIN(created_at) FROM posts WHERE created_at >= 631152000 AND state = 'visible'",
        ));
        $since = $first > 0 ? (int) gmdate('Y', $first) : $current;
        return $since < $current ? range($current, $since) : [];
    }

    /**
     * One page of the period's best posts, with the titles of their threads.
     *
     * @param list<int> $nodeIds the forums to choose from
     * @return array{items: list<array{post: Post, thread_title: string, node_id: int}>, more: bool}
     */
    public function page(string $period, array $nodeIds, int $readerId, int $limit, int $offset): array
    {
        $ranking = $nodeIds === [] ? [] : $this->ranking($period);
        if ($ranking === []) {
            return ['items' => [], 'more' => false];
        }
        $ignored = array_fill_keys($this->ignores->ignoredIds($readerId), true);
        $threads = [];
        foreach ($this->db->select(
            "SELECT p.id, p.user_id, t.title, t.node_id FROM posts p INNER JOIN threads t ON t.id = p.thread_id
             WHERE p.id IN (?) AND t.node_id IN (?) AND t.state = 'visible' AND t.is_sunk = 0 AND p.state = 'visible'",
            [$ranking, $nodeIds],
        ) as $row) {
            if (!isset($ignored[(int) $row['user_id']])) {
                $threads[(int) $row['id']] = [(string) $row['title'], (int) $row['node_id']];
            }
        }
        $shown = array_slice(array_values(array_filter($ranking, static fn (int $id): bool => isset($threads[$id]))), $offset, $limit + 1);
        $posts = [];
        foreach ($this->posts->findManyWithAuthor(array_slice($shown, 0, $limit)) as $post) {
            $posts[$post->id] = $post;
        }
        $items = [];
        foreach (array_slice($shown, 0, $limit) as $id) {
            if (isset($posts[$id], $threads[$id])) {
                $items[] = ['post' => $posts[$id], 'thread_title' => $threads[$id][0], 'node_id' => $threads[$id][1]];
            }
        }
        return ['items' => $items, 'more' => count($shown) > $limit];
    }

    /**
     * Ids of the period's most valued posts, the best first (ties: the newer
     * one first). What happened lately changes by the hour, a past year hardly.
     *
     * @return list<int>
     */
    private function ranking(string $period): array
    {
        $keep = match ($period) {
            'week', 'month' => Duration::fromMinutes(15),
            'year', 'ever' => Duration::fromHours(1),
            default => Duration::fromHours(6),
        };
        return $this->cache->remember('best_posts.' . $period, $keep, function () use ($period): array {
            [$from, $to] = $this->range($period);
            $values = [];
            foreach (['reaction_score', 'vote_count'] as $column) {
                foreach ($this->db->select(
                    "SELECT id, created_at, reaction_score + vote_count AS value FROM posts
                     WHERE {$column} > 0 AND created_at >= ? AND created_at < ? AND state = 'visible'
                     ORDER BY {$column} DESC, created_at DESC LIMIT ?",
                    [$from, $to, self::CANDIDATES],
                ) as $row) {
                    // Reactions can count against a post, so the sum may be nothing.
                    if ((int) $row['value'] > 0) {
                        $values[(int) $row['id']] = [(int) $row['value'], (int) $row['created_at']];
                    }
                }
            }
            uksort($values, static fn (int $a, int $b): int => [...$values[$b], $b] <=> [...$values[$a], $a]);
            return array_slice(array_keys($values), 0, self::KEEP);
        });
    }

    /** @return array{int, int} from (included) and to (left out) */
    private function range(string $period): array
    {
        $now = $this->clock->timestamp() + 1;
        if (isset(self::PERIODS[$period])) {
            return [self::PERIODS[$period] === 0 ? 0 : $now - self::PERIODS[$period], $now];
        }
        $year = static fn (int $year): int => new DateTimeImmutable("{$year}-01-01 00:00:00", new DateTimeZone('UTC'))->getTimestamp();
        return [$year((int) $period), min($now, $year((int) $period + 1))];
    }
}
