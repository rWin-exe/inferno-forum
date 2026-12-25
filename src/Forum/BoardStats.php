<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\User\UserSummary;
use Time\Duration;

/**
 * Board-wide totals for the index sidebar, cached briefly.
 */
final readonly class BoardStats
{
    public function __construct(
        private Connection $db,
        private Cache $cache,
    ) {
    }

    /**
     * @return array{threads: int, posts: int, members: int, newest: ?UserSummary}
     */
    public function get(): array
    {
        $data = $this->cache->remember('board.stats', Duration::fromMinutes(5), function (): array {
            $totals = $this->db->first('SELECT COALESCE(SUM(thread_count), 0) AS threads, COALESCE(SUM(post_count), 0) AS posts FROM nodes') ?? [];
            $newest = $this->db->first(
                "SELECT u.id, u.username, u.avatar_version, g.style FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id
                 WHERE u.state = 'valid' ORDER BY u.id DESC LIMIT 1",
            );
            return [
                'threads' => (int) ($totals['threads'] ?? 0),
                'posts' => (int) ($totals['posts'] ?? 0),
                'members' => (int) $this->db->scalar("SELECT COUNT(*) FROM users WHERE state = 'valid'"),
                'newest' => $newest,
            ];
        });
        return [...$data, 'newest' => $data['newest'] === null ? null : UserSummary::fromRow($data['newest'])];
    }

    public function forget(): void
    {
        $this->cache->delete('board.stats');
    }
}
