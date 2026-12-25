<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\User\UserRepository;
use Inferno\User\UserSummary;

/**
 * "Who posted?": the members who wrote visible messages in a thread, with
 * how many each, the most active first.
 */
final readonly class ThreadPosters
{
    public const int LIMIT = 200;

    public function __construct(
        private Connection $db,
        private UserRepository $users,
    ) {
    }

    /**
     * @return array{posters: list<array{user: UserSummary, count: int}>, total: int}
     */
    public function forThread(int $threadId): array
    {
        $rows = $this->db->select(
            "SELECT user_id, username, COUNT(*) AS messages, MIN(id) AS first_id FROM posts
             WHERE thread_id = ? AND state = 'visible'
             GROUP BY user_id, username
             ORDER BY messages DESC, first_id ASC
             LIMIT " . (self::LIMIT + 1),
            [$threadId],
        );
        $total = count($rows) > self::LIMIT
            ? (int) $this->db->scalar("SELECT COUNT(*) FROM (SELECT 1 FROM posts WHERE thread_id = ? AND state = 'visible' GROUP BY user_id, username) grouped", [$threadId])
            : count($rows);
        $rows = array_slice($rows, 0, self::LIMIT);
        $summaries = $this->users->summaries(array_map(static fn (array $r): int => (int) $r['user_id'], $rows));
        return [
            'posters' => array_map(static fn (array $r): array => [
                'user' => $summaries[(int) $r['user_id']] ?? UserSummary::guest((string) $r['username']),
                'count' => (int) $r['messages'],
            ], $rows),
            'total' => $total,
        ];
    }
}
