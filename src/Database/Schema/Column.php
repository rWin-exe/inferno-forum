<?php

declare(strict_types=1);

namespace Inferno\Database\Schema;

/**
 * Fluent column definition collected by a {@see Blueprint}.
 */
final class Column
{
    public private(set) bool $nullable = false;
    public private(set) bool $hasDefault = false;
    public private(set) mixed $default = null;
    /** ASCII charset + binary collation on MySQL (hashes, tokens, codes). */
    public private(set) bool $ascii = false;
    /** Exact (byte-wise) comparison on MySQL, matching PostgreSQL/SQLite semantics. */
    public private(set) bool $binary = false;

    public function __construct(
        public readonly string $name,
        public readonly ColumnType $type,
        public readonly ?int $length = null,
    ) {
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;
        return $this;
    }

    public function default(int|float|string|bool|null $value): self
    {
        $this->hasDefault = true;
        $this->default = $value;
        return $this;
    }

    public function ascii(): self
    {
        $this->ascii = true;
        return $this;
    }

    public function binary(): self
    {
        $this->binary = true;
        return $this;
    }
}
