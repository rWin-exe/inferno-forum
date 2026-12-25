<?php

declare(strict_types=1);

namespace Inferno\Database\Dialect;

use Inferno\Database\Schema\Column;
use Inferno\Database\Schema\ColumnType;
use Inferno\Database\Schema\Index;
use Override;

abstract class AbstractDialect implements Dialect
{
    #[Override]
    public function quote(string $identifier): string
    {
        if (str_contains($identifier, '.')) {
            return implode('.', array_map($this->quote(...), explode('.', $identifier)));
        }
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    #[Override]
    public function connectionStatements(): array
    {
        return [];
    }

    #[Override]
    public function createIndex(string $table, Index $index): string
    {
        return sprintf(
            'CREATE %sINDEX %s ON %s (%s)',
            $index->unique ? 'UNIQUE ' : '',
            $this->quote($index->name),
            $this->quote($table),
            implode(', ', array_map($this->quote(...), $index->columns)),
        );
    }

    #[Override]
    public function dropIndex(string $table, string $name): string
    {
        return 'DROP INDEX ' . $this->quote($name);
    }

    #[Override]
    public function upsert(string $table, array $columns, array $conflict, array $update): string
    {
        $set = $update === []
            ? 'NOTHING'
            : 'UPDATE SET ' . implode(', ', array_map(fn (string $c): string => "{$this->quote($c)} = excluded.{$this->quote($c)}", $update));

        return $this->insertPrefix($table, $columns)
            . ' ON CONFLICT (' . implode(', ', array_map($this->quote(...), $conflict)) . ') DO ' . $set;
    }

    #[Override]
    public function insertIgnore(string $table, array $columns, array $conflict): string
    {
        return $this->insertPrefix($table, $columns)
            . ' ON CONFLICT (' . implode(', ', array_map($this->quote(...), $conflict)) . ') DO NOTHING';
    }

    public function resetIdentity(string $table, string $column = 'id'): ?string
    {
        return null;
    }

    #[Override]
    public function iLike(): string
    {
        return 'LIKE';
    }

    #[Override]
    public function random(): string
    {
        return 'RANDOM()';
    }

    #[Override]
    public function lockRows(): string
    {
        return ' FOR UPDATE';
    }

    /**
     * @param list<string> $columns
     */
    protected function insertPrefix(string $table, array $columns): string
    {
        return sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->quote($table),
            implode(', ', array_map($this->quote(...), $columns)),
            implode(', ', array_fill(0, count($columns), '?')),
        );
    }

    protected function columnDefinition(Column $column): string
    {
        $sql = $this->quote($column->name) . ' ' . $this->columnType($column);
        if ($column->type === ColumnType::Id) {
            return $sql;
        }
        $sql .= $column->nullable ? ' NULL' : ' NOT NULL';
        if ($column->hasDefault && $this->supportsDefault($column)) {
            $sql .= ' DEFAULT ' . $this->literal($column->default);
        }
        return $sql;
    }

    protected function supportsDefault(Column $column): bool
    {
        return true;
    }

    protected function literal(mixed $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value), is_float($value) => (string) $value,
            is_string($value) => "'" . str_replace("'", "''", $value) . "'",
            default => throw new \InvalidArgumentException('A column default must be null, a boolean, a number or text.'),
        };
    }

    abstract protected function columnType(Column $column): string;
}
