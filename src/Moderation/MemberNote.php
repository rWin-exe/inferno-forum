<?php

declare(strict_types=1);

namespace Inferno\Moderation;

/** A note staff keep about a member, shown only in the member's case file. */
final readonly class MemberNote
{
    public function __construct(
        public int $id,
        public int $userId,
        public int $authorId,
        public string $authorName,
        public string $body,
        public int $createdAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row member_notes columns
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['user_id'],
            (int) $row['author_user_id'],
            (string) $row['author_username'],
            (string) $row['body'],
            (int) $row['created_at'],
        );
    }
}
