<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Group\GroupAccess;

/**
 * A group as members mention it: "@name" in a post alerts its members.
 */
final readonly class GroupMention
{
    /** Staff, and the group's own members, may alert it. */
    public const string BY_STAFF = 'staff';

    /** Every member who may post may alert it. */
    public const string BY_MEMBERS = 'members';

    public function __construct(
        public int $id,
        /** As written after "@". */
        public string $name,
        public string $title,
        /** Who may alert the group: BY_STAFF or BY_MEMBERS. */
        public string $mentionableBy = self::BY_STAFF,
        /** Only its members know of the group, so nobody else is offered its name, whatever $mentionableBy says. */
        public bool $isPrivate = false,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row user_groups columns
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            name: (string) $row['mention_name'],
            title: (string) $row['title'],
            mentionableBy: ($row['mentionable_by'] ?? '') === self::BY_MEMBERS ? self::BY_MEMBERS : self::BY_STAFF,
            isPrivate: ($row['access'] ?? '') === GroupAccess::Private->value,
        );
    }
}
