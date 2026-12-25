<?php

declare(strict_types=1);

namespace Inferno\Database\Dialect;

use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Column;
use Inferno\Database\Schema\ColumnType;
use Override;

final class SqliteDialect extends AbstractDialect
{
    #[Override]
    public function name(): string
    {
        return 'sqlite';
    }

    #[Override]
    public function connectionStatements(): array
    {
        return [
            'PRAGMA journal_mode = WAL',      // readers never block the writer
            'PRAGMA synchronous = NORMAL',    // durable with WAL, far fewer fsyncs
            'PRAGMA busy_timeout = 5000',
            'PRAGMA temp_store = MEMORY',
            'PRAGMA cache_size = -16000',     // 16 MB page cache
            'PRAGMA foreign_keys = OFF',
        ];
    }

    /**
     * SQLite never gathers statistics on its own; without them it can pick an
     * index that matches a filter but then sorts the whole table. A sampled
     * ANALYZE (analysis_limit) stays fast on large databases, but it stops
     * counting at a thousand rows for one value: tables that are named are
     * looked at in full.
     */
    #[Override]
    public function statisticsStatements(array $filled = []): array
    {
        return $filled === []
            ? ['PRAGMA analysis_limit = 1000', 'ANALYZE']
            : ['PRAGMA analysis_limit = 0', ...array_map(fn (string $table): string => 'ANALYZE ' . $this->quote($table), $filled)];
    }

    /** Transactions are begun as IMMEDIATE (see Connection): only one at a time writes. */
    #[Override]
    public function lockRows(): string
    {
        return '';
    }

    #[Override]
    public function createTable(Blueprint $table): array
    {
        $definitions = array_map($this->columnDefinition(...), $table->columns);
        $isAutoIncrement = array_any($table->columns, static fn (Column $c): bool => $c->type === ColumnType::Id);
        if ($table->primaryKey !== [] && !$isAutoIncrement) {
            $definitions[] = 'PRIMARY KEY (' . implode(', ', array_map($this->quote(...), $table->primaryKey)) . ')';
        }

        $statements = ['CREATE TABLE ' . $this->quote($table->table) . " (\n  " . implode(",\n  ", $definitions) . "\n)"];
        foreach ($table->indexes as $index) {
            $statements[] = $this->createIndex($table->table, $index);
        }
        return $statements;
    }

    #[Override]
    public function addColumn(string $table, Column $column): string
    {
        return 'ALTER TABLE ' . $this->quote($table) . ' ADD COLUMN ' . $this->columnDefinition($column);
    }

    #[Override]
    public function hasTableQuery(): string
    {
        return "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?";
    }

    #[Override]
    protected function columnType(Column $column): string
    {
        return match ($column->type) {
            ColumnType::Id => 'INTEGER PRIMARY KEY AUTOINCREMENT',
            ColumnType::SmallInteger, ColumnType::Integer, ColumnType::BigInteger, ColumnType::Boolean => 'INTEGER',
            ColumnType::String => "VARCHAR({$column->length})",
            ColumnType::Text, ColumnType::LongText => 'TEXT',
            ColumnType::Float => 'REAL',
        };
    }
}
