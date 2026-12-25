<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Support\Str;

/**
 * Notes staff keep about a member: what was agreed, what to watch for. Only
 * staff who may open the member's case file read them; the member never does.
 */
final readonly class MemberNotes
{
    public const int MAX_LENGTH = 2000;

    public function __construct(
        private Connection $db,
        private Clock $clock,
    ) {
    }

    /** Saves a note; null when nothing is left of it once cleaned. */
    public function add(Visitor $author, int $userId, string $body): ?int
    {
        $user = $author->requireMember();
        $body = mb_substr(trim(Str::clean($body)), 0, self::MAX_LENGTH);
        if ($body === '') {
            return null;
        }
        return $this->db->insert('member_notes', [
            'user_id' => $userId,
            'author_user_id' => $user->id,
            'author_username' => $user->username,
            'body' => $body,
            'created_at' => $this->clock->timestamp(),
        ]);
    }

    public function find(int $id): ?MemberNote
    {
        $row = $this->db->first('SELECT * FROM member_notes WHERE id = ?', [$id]);
        return $row === null ? null : MemberNote::fromRow($row);
    }

    /**
     * @param list<int> $ids
     * @return array<int, MemberNote>
     */
    public function findMany(array $ids): array
    {
        $notes = [];
        foreach ($ids === [] ? [] : $this->db->select('SELECT * FROM member_notes WHERE id IN (?)', [$ids]) as $row) {
            $note = MemberNote::fromRow($row);
            $notes[$note->id] = $note;
        }
        return $notes;
    }

    public function count(int $userId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM member_notes WHERE user_id = ?', [$userId]);
    }

    /** Whoever wrote a note may remove it, and so may whoever manages members. */
    public function canDelete(Visitor $visitor, MemberNote $note): bool
    {
        return !$visitor->isGuest && ($note->authorId === $visitor->id || $visitor->can(Permission::AdminMembers));
    }

    public function delete(MemberNote $note): void
    {
        $this->db->delete('member_notes', ['id' => $note->id]);
    }
}
