<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;

/**
 * Recomputes derived thread data after moderation changes the set of
 * visible posts. Writes only rows whose values actually change, and works
 * on a range of threads at once so a rebuild of the whole board needs two
 * statements per few hundred threads instead of several per thread.
 */
final readonly class ThreadMaintenance
{
    public function __construct(private Connection $db)
    {
    }

    /**
     * Visible posts get consecutive positions; hidden (moderated/deleted)
     * posts take the position of the next visible post so they render in
     * context for moderators.
     */
    public function rebuildPositions(int $threadId): void
    {
        $this->positions($threadId, $threadId);
    }

    /**
     * @return bool false when the thread has no visible posts left
     */
    public function rebuildCounters(int $threadId): bool
    {
        return $this->counters($threadId, $threadId) > 0;
    }

    /**
     * Positions, then counters, of every thread whose id lies in the range.
     * Threads without visible posts keep their counters.
     *
     * @return int threads in the range that have visible posts
     */
    public function rebuildRange(int $fromId, int $toId): int
    {
        $this->positions($fromId, $toId);
        return $this->counters($fromId, $toId);
    }

    private function positions(int $fromId, int $toId): void
    {
        // The number of visible posts before each post, in the order they were written.
        $positions = "SELECT id, SUM(CASE WHEN state = 'visible' THEN 1 ELSE 0 END)
                OVER (PARTITION BY thread_id ORDER BY created_at, id ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW)
                - CASE WHEN state = 'visible' THEN 1 ELSE 0 END AS new_position
            FROM posts WHERE thread_id BETWEEN ? AND ?";
        $this->db->execute(match ($this->db->driver()) {
            'mysql' => "UPDATE posts INNER JOIN ({$positions}) x ON x.id = posts.id
                SET posts.position = x.new_position WHERE posts.position <> x.new_position",
            default => "UPDATE posts SET position = x.new_position FROM ({$positions}) x
                WHERE x.id = posts.id AND posts.position <> x.new_position",
        }, [$fromId, $toId]);
    }

    private function counters(int $fromId, int $toId): int
    {
        // The first and the last visible post of each thread, with the thread's stored values.
        $rows = $this->db->select(
            "SELECT x.thread_id, x.visible, x.id, x.user_id, x.username, x.created_at, x.first_rank, x.last_rank,
                t.reply_count, t.first_post_id, t.last_post_id, t.last_post_at, t.last_post_user_id, t.last_post_username,
                t.bumped_at, t.is_sunk, t.created_at AS started_at
            FROM (
                SELECT thread_id, id, user_id, username, created_at,
                    COUNT(*) OVER (PARTITION BY thread_id) AS visible,
                    ROW_NUMBER() OVER (PARTITION BY thread_id ORDER BY position, id) AS first_rank,
                    ROW_NUMBER() OVER (PARTITION BY thread_id ORDER BY position DESC, id DESC) AS last_rank
                FROM posts WHERE thread_id BETWEEN ? AND ? AND state = 'visible'
            ) x
            INNER JOIN threads t ON t.id = x.thread_id
            WHERE x.first_rank = 1 OR x.last_rank = 1",
            [$fromId, $toId],
        );
        $threads = [];
        foreach ($rows as $row) {
            $id = (int) $row['thread_id'];
            $threads[$id]['stored'] = [
                'reply_count' => (int) $row['reply_count'],
                'first_post_id' => (int) $row['first_post_id'],
                'last_post_id' => (int) $row['last_post_id'],
                'last_post_at' => (int) $row['last_post_at'],
                'last_post_user_id' => (int) $row['last_post_user_id'],
                'last_post_username' => (string) $row['last_post_username'],
                'bumped_at' => (int) $row['bumped_at'],
            ];
            $threads[$id]['reply_count'] = max(0, (int) $row['visible'] - 1);
            if ((int) $row['first_rank'] === 1) {
                $threads[$id]['first_post_id'] = (int) $row['id'];
            }
            if ((int) $row['last_rank'] === 1) {
                $threads[$id]['last_post_id'] = (int) $row['id'];
                $threads[$id]['last_post_at'] = (int) $row['created_at'];
                $threads[$id]['last_post_user_id'] = (int) $row['user_id'];
                $threads[$id]['last_post_username'] = (string) $row['username'];
                // A sunk thread is listed by when it was started.
                $threads[$id]['bumped_at'] = (int) $row[$row['is_sunk'] ? 'started_at' : 'created_at'];
            }
        }
        foreach ($threads as $id => $values) {
            $stored = $values['stored'];
            unset($values['stored']);
            ksort($values);
            ksort($stored);
            if ($values !== $stored) {
                $this->db->update('threads', $values, ['id' => $id]);
            }
        }
        return count($threads);
    }
}
