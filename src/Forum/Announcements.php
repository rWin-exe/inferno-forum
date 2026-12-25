<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;

/**
 * Threads announced beyond their own forum: in chosen forums or in all of
 * them, from a start until an end. They are listed with the pinned threads
 * of those forums, for readers who may read the thread itself.
 */
final readonly class Announcements
{
    /** Shown in one forum at most. */
    private const int PER_FORUM = 10;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private ThreadRepository $threads,
        private ForumPolicy $policy,
    ) {
    }

    /**
     * Threads of other forums announced in this one now, newest first.
     *
     * @return list<Thread>
     */
    public function shownIn(Visitor $visitor, Node $node, int $readCutoff): array
    {
        $now = $this->clock->timestamp();
        $ids = $this->db->ints(
            "SELECT t.id FROM threads t
             WHERE t.state = 'visible' AND t.node_id <> ? AND t.id IN (
                 SELECT a.thread_id FROM thread_announcements a
                 WHERE (a.node_id = ? OR a.node_id = 0) AND a.starts_at <= ? AND (a.ends_at = 0 OR a.ends_at > ?)
             )
             ORDER BY t.created_at DESC, t.id DESC LIMIT " . self::PER_FORUM,
            [$node->id, $node->id, $now, $now],
        );
        return array_values(array_filter(
            $this->threads->listed($ids, $visitor->id, $readCutoff),
            fn (Thread $thread): bool => $this->policy->canViewThread($visitor, $thread),
        ));
    }

    /**
     * Where and when a thread is announced, or null when it is not.
     *
     * @return array{all: bool, forums: list<int>, starts_at: int, ends_at: int}|null
     */
    public function of(int $threadId): ?array
    {
        $rows = $this->db->select('SELECT node_id, starts_at, ends_at FROM thread_announcements WHERE thread_id = ? ORDER BY node_id', [$threadId]);
        if ($rows === []) {
            return null;
        }
        $forums = array_map(static fn (array $row): int => (int) $row['node_id'], $rows);
        return [
            'all' => in_array(0, $forums, true),
            'forums' => array_values(array_filter($forums, static fn (int $id): bool => $id > 0)),
            'starts_at' => (int) $rows[0]['starts_at'],
            'ends_at' => (int) $rows[0]['ends_at'],
        ];
    }

    /**
     * Announces a thread in these forums, or in all of them, replacing what
     * was set before.
     *
     * @param list<int> $forumIds
     */
    public function save(int $threadId, bool $all, array $forumIds, int $startsAt, int $endsAt): void
    {
        $this->db->transaction(function (Connection $db) use ($threadId, $all, $forumIds, $startsAt, $endsAt): void {
            $db->execute('DELETE FROM thread_announcements WHERE thread_id = ?', [$threadId]);
            $db->insertMany('thread_announcements', array_map(
                static fn (int $nodeId): array => ['thread_id' => $threadId, 'node_id' => $nodeId, 'starts_at' => $startsAt, 'ends_at' => $endsAt],
                $all ? [0] : array_values(array_unique($forumIds)),
            ));
        });
    }

    public function end(int $threadId): bool
    {
        return $this->db->execute('DELETE FROM thread_announcements WHERE thread_id = ?', [$threadId]) > 0;
    }

    /** When threads are merged: the announcements of the one that goes on with the other, unless it has its own. */
    public function carry(int $fromThreadId, int $toThreadId): void
    {
        if ($this->db->scalar('SELECT 1 FROM thread_announcements WHERE thread_id = ?', [$toThreadId]) === null) {
            $this->db->execute('UPDATE thread_announcements SET thread_id = ? WHERE thread_id = ?', [$toThreadId, $fromThreadId]);
        }
        $this->db->execute('DELETE FROM thread_announcements WHERE thread_id = ?', [$fromThreadId]);
    }
}
