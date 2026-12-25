<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Support\Str;

final readonly class Tag
{
    public function __construct(
        public int $id,
        public string $name,
        public int $useCount,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self((int) $row['id'], (string) $row['name'], (int) $row['use_count']);
    }

    public function slug(): string
    {
        return Str::slug($this->name);
    }
}
