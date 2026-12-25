<?php

declare(strict_types=1);

namespace Inferno\Database\Schema;

final readonly class Index
{
    /**
     * @param list<string> $columns
     */
    public function __construct(
        public string $name,
        public array $columns,
        public bool $unique,
    ) {
    }
}
