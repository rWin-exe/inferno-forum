<?php

declare(strict_types=1);

namespace Inferno\Import;

use Closure;
use Generator;
use Inferno\Database\Connection;

/**
 * The tables of the forum to import, by the names its software gives them.
 * Large ones are read a part at a time, so that they need not fit in memory.
 */
final class SourceTables
{
    /** @var array<string, bool> what has() and hasColumn() found; asked often, and the old forum does not change */
    private array $known = [];

    /**
     * @param Closure(string): string $names what the forum calls a table, with the prefix of its own
     * @param CharsetRepair|null $repair for a database that says its texts are in a character set they are not in
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Closure $names,
        public ?CharsetRepair $repair = null,
    ) {
    }

    public function name(string $table): string
    {
        return ($this->names)($table);
    }

    /** Whether there is a table. */
    public function has(string $table): bool
    {
        $name = $this->name($table);
        return $this->known[$name] ??= $this->answers("SELECT * FROM {$name} WHERE 1 = 0");
    }

    /** Whether a table has a column (one an extension or a later version added). */
    public function hasColumn(string $table, string $column): bool
    {
        $name = $this->name($table);
        return $this->known["{$name}.{$column}"] ??= $this->answers("SELECT {$column} FROM {$name} WHERE 1 = 0");
    }

    private function answers(string $sql): bool
    {
        try {
            $this->db->select($sql);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param list<mixed> $parameters
     * @return list<array<string, scalar|null>>
     */
    public function select(string $sql, array $parameters = []): array
    {
        $rows = $this->db->select($sql, $parameters);
        return $this->repair === null ? $rows : array_map($this->repair->row(...), $rows);
    }

    /**
     * The first column of the first row.
     *
     * @param list<mixed> $parameters
     */
    public function scalar(string $sql, array $parameters = []): int|float|string|bool|null
    {
        $row = $this->first($sql, $parameters);
        return $row === null ? null : $row[array_key_first($row) ?? ''] ?? null;
    }

    /**
     * The first column of each row, as numbers.
     *
     * @param list<mixed> $parameters
     * @return list<int>
     */
    public function ints(string $sql, array $parameters = []): array
    {
        return $this->db->ints($sql, $parameters);
    }

    /**
     * @param list<mixed> $parameters
     * @return array<string, scalar|null>|null
     */
    public function first(string $sql, array $parameters = []): ?array
    {
        $row = $this->db->first($sql, $parameters);
        return $row === null || $this->repair === null ? $row : $this->repair->row($row);
    }

    /**
     * Rows of a table in the order of their numbers, a batch at a time, after $after.
     * The columns must include the one with the numbers.
     *
     * @param list<mixed> $parameters for the condition
     * @return Generator<int, list<array<string, scalar|null>>>
     */
    public function batches(string $table, string $id, int $after, string $condition = '1 = 1', array $parameters = [], int $size = 500, string $columns = '*'): Generator
    {
        $last = $after;
        while (true) {
            $rows = $this->select(
                "SELECT {$columns} FROM {$this->name($table)} WHERE ({$condition}) AND {$id} > ? ORDER BY {$id} LIMIT {$size}",
                [...$parameters, $last],
            );
            if ($rows === []) {
                return;
            }
            $last = (int) $rows[array_key_last($rows)][$id];
            yield $rows;
        }
    }

    /**
     * The rows of a table that has no number of its own (who watches which
     * topic), a page at a time in the order of two columns. The two must
     * tell the rows apart (among those the condition selects).
     *
     * @return Generator<int, list<array<string, scalar|null>>>
     */
    public function pairs(string $table, string $first, string $second, string $columns, int $size = 1000, string $condition = '1 = 1'): Generator
    {
        [$a, $b] = [0, 0];
        while (true) {
            $rows = $this->select(
                "SELECT {$columns} FROM {$this->name($table)} WHERE ({$condition}) AND ({$first} > ? OR ({$first} = ? AND {$second} > ?)) ORDER BY {$first}, {$second} LIMIT {$size}",
                [$a, $a, $b],
            );
            if ($rows === []) {
                return;
            }
            $last = $rows[array_key_last($rows)];
            [$a, $b] = [(int) $last[$first], (int) $last[$second]];
            yield $rows;
        }
    }
}
