<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\User;

/**
 * Unread tracking with bounded storage: a thread is unread when its last
 * post is newer than the latest of (thread marker, forum marker, the
 * member's "mark everything read" time, and the read-marking window).
 */
final class ReadTracker
{
    /** @var array<int, array<int, int>> user id => node id => read time */
    private array $nodeReads = [];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Settings $settings,
    ) {
    }

    /** Anything older than this is considered read. */
    public function cutoff(?User $user): int
    {
        $window = $this->clock->timestamp() - 86400 * $this->settings->int(Setting::ReadMarkingDays);
        return max($window, $user->forumReadAt ?? 0);
    }

    /**
     * @return array<int, int> node id => read time
     */
    public function nodeReadTimes(int $userId): array
    {
        if ($userId === 0) {
            return [];
        }
        return $this->nodeReads[$userId] ??= array_map(intval(...), $this->db->intPairs('SELECT node_id, read_at FROM node_reads WHERE user_id = ?', [$userId]));
    }

    /** Effective read time of one forum for a member. */
    public function nodeCutoff(?User $user, int $nodeId): int
    {
        if ($user === null) {
            return PHP_INT_MAX;
        }
        return max($this->cutoff($user), $this->nodeReadTimes($user->id)[$nodeId] ?? 0);
    }

    public function threadReadTime(?User $user, Thread $thread): int
    {
        if ($user === null) {
            return PHP_INT_MAX;
        }
        $marker = (int) $this->db->scalar('SELECT read_at FROM thread_reads WHERE user_id = ? AND thread_id = ?', [$user->id, $thread->id]);
        return max($marker, $this->nodeCutoff($user, $thread->nodeId));
    }

    /**
     * @param array<int, true> $ignored forums the member ignores, which never count as unread
     */
    public function isNodeUnread(?User $user, NodeStats $stats, int $nodeId, NodeTree $tree, array $ignored = []): bool
    {
        if ($user === null || $stats->latest === null) {
            return false;
        }
        // Unread if any forum in the subtree has a post newer than that forum's marker.
        foreach ([$nodeId, ...$tree->descendantIds($nodeId)] as $id) {
            $node = $tree->get($id);
            if ($node !== null && !isset($ignored[$id]) && $node->lastPostAt > $this->nodeCutoff($user, $id)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Marks a thread read up to $time; marks the forum read as well when no
     * unread threads remain in it. New replies to a sunk thread do not keep
     * the forum unread, as they do not make it unread.
     */
    public function markThreadRead(User $user, Thread $thread, int $time, int $currentReadTime): void
    {
        if ($time <= $currentReadTime) {
            return;
        }
        $this->db->upsert('thread_reads', ['user_id' => $user->id, 'thread_id' => $thread->id, 'read_at' => $time], ['user_id', 'thread_id']);

        $nodeCutoff = $this->nodeCutoff($user, $thread->nodeId);
        $unreadRemaining = $this->db->scalar(
            "SELECT 1 FROM threads t
             LEFT JOIN thread_reads r ON r.thread_id = t.id AND r.user_id = ?
             WHERE t.node_id = ? AND t.state = 'visible' AND t.bumped_at > ?
               AND (r.read_at IS NULL OR r.read_at < t.bumped_at)
             LIMIT 1",
            [$user->id, $thread->nodeId, $nodeCutoff],
        );
        if ($unreadRemaining === null) {
            $this->markNodeRead($user->id, $thread->nodeId);
        }
    }

    /**
     * @param list<int> $descendantIds also marked
     */
    public function markNodeRead(int $userId, int $nodeId, array $descendantIds = []): void
    {
        $now = $this->clock->timestamp();
        foreach ([$nodeId, ...$descendantIds] as $id) {
            $this->db->upsert('node_reads', ['user_id' => $userId, 'node_id' => $id, 'read_at' => $now], ['user_id', 'node_id']);
        }
        unset($this->nodeReads[$userId]);
    }

    public function markAllRead(int $userId): void
    {
        $this->db->update('users', ['forum_read_at' => $this->clock->timestamp()], ['id' => $userId]);
        $this->db->delete('node_reads', ['user_id' => $userId]);
        unset($this->nodeReads[$userId]);
    }

    /** Removes markers that no longer matter (older than the read window). */
    public function prune(): int
    {
        $cutoff = $this->clock->timestamp() - 86400 * $this->settings->int(Setting::ReadMarkingDays);
        return $this->db->execute('DELETE FROM thread_reads WHERE read_at < ?', [$cutoff])
            + $this->db->execute('DELETE FROM node_reads WHERE read_at < ?', [$cutoff]);
    }
}
