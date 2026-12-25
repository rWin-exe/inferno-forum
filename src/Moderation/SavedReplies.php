<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\Node;
use Inferno\Forum\Thread;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Support\Value;

/**
 * Saved replies: texts the team inserts into replies, each moderator's own
 * or shared with the whole team, offered in some forums or in all of them.
 * Shared ones are written by those who manage the forums. Their
 * placeholders are filled in for the thread at hand (see Placeholders).
 */
final readonly class SavedReplies
{
    public const int MAX_LENGTH = 20_000;

    public function __construct(
        private Connection $db,
        private Clock $clock,
    ) {
    }

    /** Who may keep and use saved replies: the team. */
    public function mayUse(Visitor $visitor): bool
    {
        return !$visitor->isGuest && $visitor->isModerator();
    }

    /** Who may write shared ones: who manages the forums. */
    public function mayShare(Visitor $visitor): bool
    {
        return $this->mayUse($visitor) && $visitor->can(Permission::AdminNodes);
    }

    /**
     * The visitor's own saved replies and the shared ones, their own first,
     * then by title; with a forum, those offered there.
     *
     * @return list<SavedReply>
     */
    public function forVisitor(Visitor $visitor, ?int $nodeId = null): array
    {
        if (!$this->mayUse($visitor)) {
            return [];
        }
        $replies = array_map(SavedReply::fromRow(...), $this->db->select(
            'SELECT * FROM saved_replies WHERE user_id = ? OR is_shared = ? ORDER BY is_shared, title, id',
            [$visitor->id, true],
        ));
        return array_values(array_filter($replies, static fn (SavedReply $reply): bool => $nodeId === null || $reply->isOfferedIn($nodeId)));
    }

    public function find(int $id): ?SavedReply
    {
        $row = $this->db->first('SELECT * FROM saved_replies WHERE id = ?', [$id]);
        return $row === null ? null : SavedReply::fromRow($row);
    }

    /** Whether the visitor may use this one: their own, or a shared one. */
    public function canUse(Visitor $visitor, SavedReply $reply): bool
    {
        return $this->mayUse($visitor) && ($reply->isShared || $reply->userId === $visitor->id);
    }

    /** Whether the visitor may change or delete it: their own, and shared ones for who may share. */
    public function canManage(Visitor $visitor, SavedReply $reply): bool
    {
        return $reply->isShared ? $this->mayShare($visitor) : $this->mayUse($visitor) && $reply->userId === $visitor->id;
    }

    /**
     * @param list<int> $nodeIds
     */
    public function save(Visitor $visitor, ?SavedReply $reply, string $title, string $message, bool $shared, array $nodeIds): int
    {
        $values = [
            'title' => $title,
            'message' => $message,
            'is_shared' => $shared,
            'node_ids' => $nodeIds === [] ? null : json_encode(array_values(array_unique($nodeIds)), JSON_THROW_ON_ERROR),
            'updated_at' => $this->clock->timestamp(),
        ];
        if ($reply === null) {
            return $this->db->insert('saved_replies', [...$values, 'user_id' => $visitor->id, 'created_at' => $this->clock->timestamp()]);
        }
        // A shared reply made personal again becomes the editor's own.
        $this->db->update('saved_replies', [...$values, 'user_id' => $shared ? $reply->userId : $visitor->id], ['id' => $reply->id]);
        return $reply->id;
    }

    public function delete(SavedReply $reply): void
    {
        $this->db->delete('saved_replies', ['id' => $reply->id]);
    }

    /** The reply's text for this thread, with its placeholders filled in. */
    public function textFor(Visitor $visitor, SavedReply $reply, Thread $thread, ?Node $forum): string
    {
        return Placeholders::fill($reply->message, $visitor, $thread, $forum);
    }

    /**
     * @param list<mixed> $ids
     * @return list<int>
     */
    public static function nodeIds(array $ids): array
    {
        return array_values(array_filter(Value::ints($ids), static fn (int $id): bool => $id > 0));
    }
}
