<?php

declare(strict_types=1);

namespace Inferno\User;

/**
 * Slim, read-only member projection used for lists (post authors, online
 * members, last posters). Construct from joined columns to avoid N+1 loads.
 */
final readonly class UserSummary implements Identity
{
    public function __construct(
        public int $id,
        public string $username,
        public int $avatarVersion = 0,
        public string $styleClass = '',
    ) {
    }

    /** Placeholder for content whose author account no longer exists. */
    public static function guest(string $username): self
    {
        return new self(0, $username);
    }

    /**
     * Hydrates from a row using a column prefix, e.g. "author_" for
     * author_id, author_username, author_avatar_version, author_style.
     *
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row, string $prefix = ''): self
    {
        return new self(
            (int) ($row[$prefix . 'id'] ?? 0),
            (string) ($row[$prefix . 'username'] ?? ''),
            (int) ($row[$prefix . 'avatar_version'] ?? 0),
            (string) ($row[$prefix . 'style'] ?? ''),
        );
    }
}
