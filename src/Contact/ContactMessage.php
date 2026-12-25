<?php

declare(strict_types=1);

namespace Inferno\Contact;

use Inferno\Support\Value;

/** One message from the contact form, as the team handles it. */
final readonly class ContactMessage
{
    public function __construct(
        public int $id,
        /** The member who wrote, or 0 for a guest. */
        public int $userId,
        public string $name,
        public string $email,
        public string $subject,
        public string $message,
        public string $ip,
        public string $locale,
        public bool $isOpen,
        public int $assignedUserId,
        public int $assignedAt,
        public int $closedAt,
        public int $repliedAt,
        public int $createdAt,
        public int $lastActivityAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: Value::int($row['id']),
            userId: Value::int($row['user_id']),
            name: Value::string($row['name']),
            email: Value::string($row['email']),
            subject: Value::string($row['subject']),
            message: Value::string($row['message']),
            ip: Value::string($row['ip']),
            locale: Value::string($row['locale']),
            isOpen: Value::string($row['state']) === 'open',
            assignedUserId: Value::int($row['assigned_user_id']),
            assignedAt: Value::int($row['assigned_at']),
            closedAt: Value::int($row['closed_at']),
            repliedAt: Value::int($row['replied_at']),
            createdAt: Value::int($row['created_at']),
            lastActivityAt: Value::int($row['last_activity_at']),
        );
    }
}
