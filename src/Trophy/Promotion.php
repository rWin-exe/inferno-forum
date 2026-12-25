<?php

declare(strict_types=1);

namespace Inferno\Trophy;

final readonly class Promotion
{
    public function __construct(
        public int $id,
        public string $title,
        public int $groupId,
        public Criteria $criteria,
        public bool $isActive,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self((int) $row['id'], (string) $row['title'], (int) $row['group_id'], Criteria::fromRow($row), (bool) $row['is_active']);
    }
}
