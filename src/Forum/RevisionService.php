<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * Edit history: before a post's text changes, the version it replaces is
 * kept, with who wrote it and when. Old versions are removed after the
 * configured retention period (0 keeps them).
 */
final readonly class RevisionService
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
    ) {
    }

    /** Keeps the post's current text as a revision. Call before updating the post. */
    public function record(Post $post): void
    {
        $editorId = $post->lastEditUserId !== 0 ? $post->lastEditUserId : $post->userId;
        $username = $editorId === $post->userId
            ? $post->username
            : (string) ($this->db->scalar('SELECT username FROM users WHERE id = ?', [$editorId]) ?? '');
        $this->db->insert('post_revisions', [
            'post_id' => $post->id,
            'message' => $post->message,
            'user_id' => $editorId,
            'username' => $username,
            'created_at' => $post->lastEditAt !== 0 ? $post->lastEditAt : $post->createdAt,
            'replaced_at' => $this->clock->timestamp(),
        ]);
    }

    /**
     * @return list<PostRevision> newest first
     */
    public function forPost(int $postId): array
    {
        return array_map(PostRevision::fromRow(...), $this->db->select('SELECT * FROM post_revisions WHERE post_id = ? ORDER BY id DESC', [$postId]));
    }

    public function find(int $id): ?PostRevision
    {
        $row = $this->db->first('SELECT * FROM post_revisions WHERE id = ?', [$id]);
        return $row === null ? null : PostRevision::fromRow($row);
    }

    public function exists(int $postId): bool
    {
        return $this->db->scalar('SELECT 1 FROM post_revisions WHERE post_id = ? LIMIT 1', [$postId]) !== null;
    }

    /** Removes versions older than the retention period; returns how many. */
    public function prune(): int
    {
        $days = $this->settings->int(Setting::EditHistoryDays);
        return $days === 0 ? 0 : $this->db->execute('DELETE FROM post_revisions WHERE replaced_at < ?', [$this->clock->timestamp() - $days * 86_400]);
    }
}
