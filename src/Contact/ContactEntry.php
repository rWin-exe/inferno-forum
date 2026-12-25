<?php

declare(strict_types=1);

namespace Inferno\Contact;

use Inferno\Support\Value;
use Inferno\User\UserSummary;

/**
 * Something the team did with a contact message: a reply sent by e-mail, a
 * note among themselves, closing or opening it again, handing it on.
 */
final readonly class ContactEntry
{
    public const array KINDS = ['reply', 'note', 'closed', 'reopened', 'assigned', 'unassigned'];

    public function __construct(
        public int $id,
        public UserSummary $author,
        public string $kind,
        public string $body,
        public string $assignedUsername,
        public int $createdAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: Value::int($row['id']),
            author: new UserSummary(Value::int($row['user_id']), Value::string($row['username'])),
            kind: Value::string($row['kind']),
            body: Value::string($row['body']),
            assignedUsername: Value::string($row['assigned_username']),
            createdAt: Value::int($row['created_at']),
        );
    }
}
