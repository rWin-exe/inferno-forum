<?php

declare(strict_types=1);

namespace Inferno\Forum;

/** An earlier version of a post. */
final readonly class PostRevision
{
    public function __construct(
        public int $id,
        public int $postId,
        public string $message,
        public int $userId,
        public string $username,
        /** When this version was written. */
        public int $createdAt,
        /** When the next edit replaced it. */
        public int $replacedAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self((int) $row['id'], (int) $row['post_id'], (string) $row['message'], (int) $row['user_id'], (string) $row['username'], (int) $row['created_at'], (int) $row['replaced_at']);
    }
}
