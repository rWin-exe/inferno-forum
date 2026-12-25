<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Support\Str;

/**
 * Private bookmarks on posts. Bookmarking a thread means bookmarking its
 * first post, so one list holds both.
 */
final readonly class BookmarkService
{
    public const int NOTE_LENGTH = 250;

    public function __construct(
        private Connection $db,
        private Clock $clock,
    ) {
    }

    /** Adds the bookmark, or removes it if it exists; returns whether it exists now. */
    public function toggle(int $userId, int $postId): bool
    {
        if ($this->db->delete('bookmarks', ['user_id' => $userId, 'post_id' => $postId]) > 0) {
            return false;
        }
        $this->db->insertIgnore('bookmarks', ['user_id' => $userId, 'post_id' => $postId, 'note' => '', 'created_at' => $this->clock->timestamp()], ['user_id', 'post_id']);
        return true;
    }

    public function remove(int $userId, int $postId): void
    {
        $this->db->delete('bookmarks', ['user_id' => $userId, 'post_id' => $postId]);
    }

    public function setNote(int $userId, int $postId, string $note): void
    {
        $note = mb_substr(Str::squish(Str::clean($note, multiline: false)), 0, self::NOTE_LENGTH);
        $this->db->update('bookmarks', ['note' => $note], ['user_id' => $userId, 'post_id' => $postId]);
    }

    /**
     * Which of the given posts the member has bookmarked.
     *
     * @param list<int> $postIds
     * @return array<int, true>
     */
    public function bookmarkedIn(int $userId, array $postIds): array
    {
        if ($userId === 0 || $postIds === []) {
            return [];
        }
        return array_fill_keys(array_map(intval(...), $this->db->column(
            'SELECT post_id FROM bookmarks WHERE user_id = ? AND post_id IN (?)',
            [$userId, $postIds],
        )), true);
    }

    /**
     * A page of bookmarks, newest first, with the post and its thread.
     *
     * @return list<array<string, scalar|null>>
     */
    public function forUser(int $userId, int $limit, int $offset): array
    {
        return $this->db->select(
            'SELECT b.post_id, b.note, b.created_at, p.thread_id, p.user_id, p.username, p.message_html, p.state AS post_state,
                    p.created_at AS post_created_at, t.title AS thread_title, t.node_id, t.first_post_id, t.state AS thread_state, t.user_id AS thread_user_id
             FROM bookmarks b
             INNER JOIN posts p ON p.id = b.post_id
             INNER JOIN threads t ON t.id = p.thread_id
             WHERE b.user_id = ?
             ORDER BY b.created_at DESC, b.post_id DESC
             LIMIT ? OFFSET ?',
            [$userId, $limit, $offset],
        );
    }

    public function count(int $userId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM bookmarks WHERE user_id = ?', [$userId]);
    }
}
