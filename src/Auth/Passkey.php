<?php

declare(strict_types=1);

namespace Inferno\Auth;

final readonly class Passkey
{
    public function __construct(
        public int $id,
        public string $name,
        public bool $synced,
        public int $createdAt,
        public int $lastUsedAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self((int) $row['id'], (string) $row['name'], (bool) $row['backed_up'], (int) $row['created_at'], (int) $row['last_used_at']);
    }
}
