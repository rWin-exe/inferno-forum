<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use InvalidArgumentException;

/**
 * Records what happens to threads as a whole and finds the events that
 * belong on a page of a thread.
 */
final readonly class ThreadEvents
{
    /**
     * lock, unlock, stick, unstick, sink, unsink, feature and unfeature need
     * no data; move has from and to (forums); rename has old and new; merge has threads (title, node_id,
     * visible); posts_in, posts_out and split have count, visible (how many
     * of them readers could see), thread_id, title and node_id, and
     * posts_out has new when the posts started a new thread. branch, a
     * member answering a post here with a new thread, has thread_id (the new
     * thread) and post_id (the post it answers). status, the team's word on a
     * suggestion, has status and note, and for a duplicate the original's
     * thread_id, title, node_id and open. details, a change of what the
     * thread says to the fields of its forum, has changes: a list of field,
     * from and to as they are stored.
     */
    public const array EVENTS = ['lock', 'unlock', 'stick', 'unstick', 'sink', 'unsink', 'feature', 'unfeature', 'move', 'rename', 'merge', 'posts_in', 'posts_out', 'split', 'branch', 'status', 'details'];

    /** A page shows at most this many events; a thread changed more often keeps the oldest. */
    private const int PAGE_LIMIT = 100;

    public function __construct(
        private Connection $db,
        private Clock $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function record(int $threadId, string $event, int $userId, array $data = [], bool $scheduled = false): void
    {
        if (!in_array($event, self::EVENTS, true)) {
            throw new InvalidArgumentException("Unknown thread event {$event}.");
        }
        $this->db->insert('thread_events', [
            'thread_id' => $threadId,
            'event' => $event,
            'user_id' => $userId,
            'data' => $data === [] ? null : self::encode($data),
            'scheduled' => $scheduled,
            // Ids tell apart what the clock cannot: a reply in the same second as the event.
            'post_mark' => (int) $this->db->scalar('SELECT MAX(id) FROM posts'),
            'created_at' => $this->clock->timestamp(),
        ]);
    }

    /** The newest event of one kind, if there is one. */
    public function latest(int $threadId, string $event): ?ThreadEvent
    {
        $row = $this->db->first('SELECT * FROM thread_events WHERE thread_id = ? AND event = ? ORDER BY id DESC LIMIT 1', [$threadId, $event]);
        return $row === null ? null : ThreadEvent::fromRow($row);
    }

    /**
     * Corrects what an event says; when and where it happened stays.
     *
     * @param array<string, mixed> $data
     */
    public function revise(ThreadEvent $event, array $data): void
    {
        $this->db->update('thread_events', ['data' => $data === [] ? null : self::encode($data)], ['id' => $event->id]);
    }

    /**
     * The events of one page: from its first post up to the first post of the
     * next page, so that each shows right after the post it followed. The
     * first page also shows how a split-off thread began.
     *
     * @return list<ThreadEvent> oldest first
     */
    public function forPage(int $threadId, int $page, int $perPage, bool $lastPage): array
    {
        // Threads of several pages without any need no look at where this page begins and ends.
        if (($page > 1 || !$lastPage) && $this->db->scalar('SELECT 1 FROM thread_events WHERE thread_id = ? LIMIT 1', [$threadId]) === null) {
            return [];
        }
        $from = 0;
        if ($page > 1) {
            $from = $this->firstPostId($threadId, ($page - 1) * $perPage);
            if ($from === null) {
                return [];
            }
        }
        $until = $lastPage ? null : $this->firstPostId($threadId, $page * $perPage);

        $window = "(event <> 'split' AND post_mark >= ?" . ($until !== null ? ' AND post_mark < ?' : '') . ')';
        $params = [$threadId, $from, ...($until !== null ? [$until] : [])];
        $rows = $this->db->select(
            'SELECT * FROM thread_events WHERE thread_id = ? AND (' . $window . ($page === 1 ? " OR event = 'split'" : '') . ')
              ORDER BY post_mark, id LIMIT ' . self::PAGE_LIMIT,
            $params,
        );
        return array_map(ThreadEvent::fromRow(...), $rows);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The first visible post at or after a position. Posts are numbered as
     * they are written, and positions follow the order of writing.
     */
    private function firstPostId(int $threadId, int $position): ?int
    {
        $id = $this->db->scalar(
            // Not MIN(id): PostgreSQL would look for the smallest id among all posts of the board.
            "SELECT id FROM posts WHERE thread_id = ? AND state = 'visible' AND position >= ? ORDER BY position, id LIMIT 1",
            [$threadId, $position],
        );
        return $id === null ? null : (int) $id;
    }
}
