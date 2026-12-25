<?php

declare(strict_types=1);

namespace Inferno\Database\Dialect;

use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Column;
use Inferno\Database\Schema\ColumnType;
use Inferno\Database\Schema\Index;
use Override;

/**
 * MySQL 8.0+ and MariaDB 10.11+ (InnoDB, utf8mb4).
 */
final class MysqlDialect extends AbstractDialect
{
    #[Override]
    public function name(): string
    {
        return 'mysql';
    }

    #[Override]
    public function quote(string $identifier): string
    {
        if (str_contains($identifier, '.')) {
            return implode('.', array_map($this->quote(...), explode('.', $identifier)));
        }
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    #[Override]
    public function createTable(Blueprint $table): array
    {
        $definitions = array_map($this->columnDefinition(...), $table->columns);
        if ($table->primaryKey !== []) {
            $definitions[] = 'PRIMARY KEY (' . implode(', ', array_map($this->quote(...), $table->primaryKey)) . ')';
        }
        foreach ($table->indexes as $index) {
            $definitions[] = ($index->unique ? 'UNIQUE KEY ' : 'KEY ') . $this->quote($index->name)
                . ' (' . implode(', ', array_map($this->quote(...), $index->columns)) . ')';
        }

        return ['CREATE TABLE ' . $this->quote($table->table) . " (\n  " . implode(",\n  ", $definitions)
            . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci ROW_FORMAT=DYNAMIC"];
    }

    #[Override]
    public function addColumn(string $table, Column $column): string
    {
        return 'ALTER TABLE ' . $this->quote($table) . ' ADD COLUMN ' . $this->columnDefinition($column);
    }

    #[Override]
    public function createIndex(string $table, Index $index): string
    {
        return sprintf(
            'ALTER TABLE %s ADD %s %s (%s)',
            $this->quote($table),
            $index->unique ? 'UNIQUE KEY' : 'KEY',
            $this->quote($index->name),
            implode(', ', array_map($this->quote(...), $index->columns)),
        );
    }

    #[Override]
    public function dropIndex(string $table, string $name): string
    {
        return 'ALTER TABLE ' . $this->quote($table) . ' DROP INDEX ' . $this->quote($name);
    }

    #[Override]
    public function hasTableQuery(): string
    {
        return 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?';
    }

    #[Override]
    public function upsert(string $table, array $columns, array $conflict, array $update): string
    {
        // VALUES() works on both MySQL 8 (deprecated alias syntax aside) and MariaDB.
        $set = $update === []
            ? $this->quote($conflict[0]) . ' = ' . $this->quote($conflict[0])
            : implode(', ', array_map(fn (string $c): string => "{$this->quote($c)} = VALUES({$this->quote($c)})", $update));
        return $this->insertPrefix($table, $columns) . ' ON DUPLICATE KEY UPDATE ' . $set;
    }

    #[Override]
    public function insertIgnore(string $table, array $columns, array $conflict): string
    {
        // A no-op update reports 0 affected rows for existing keys, unlike INSERT IGNORE
        // which would also swallow unrelated errors.
        $column = $this->quote($conflict[0]);
        return $this->insertPrefix($table, $columns) . " ON DUPLICATE KEY UPDATE {$column} = {$column}";
    }

    #[Override]
    public function random(): string
    {
        return 'RAND()';
    }

    #[Override]
    protected function supportsDefault(Column $column): bool
    {
        return !in_array($column->type, [ColumnType::Text, ColumnType::LongText], true);
    }

    #[Override]
    protected function columnType(Column $column): string
    {
        return match ($column->type) {
            ColumnType::Id => 'INT NOT NULL AUTO_INCREMENT',
            ColumnType::SmallInteger => 'SMALLINT',
            ColumnType::Boolean => 'TINYINT',
            ColumnType::Integer => 'INT',
            ColumnType::BigInteger => 'BIGINT',
            ColumnType::String => match (true) {
                $column->ascii => "VARCHAR({$column->length}) CHARACTER SET ascii COLLATE ascii_bin",
                $column->binary => "VARCHAR({$column->length}) COLLATE utf8mb4_bin",
                default => "VARCHAR({$column->length})",
            },
            ColumnType::Text => 'TEXT',
            ColumnType::LongText => 'MEDIUMTEXT',
            ColumnType::Float => 'DOUBLE',
        };
    }

    /** InnoDB looks again by itself once a tenth of a table has changed, only not at once. */
    #[Override]
    public function statisticsStatements(array $filled = []): array
    {
        return $filled === [] ? [] : ['ANALYZE TABLE ' . implode(', ', array_map($this->quote(...), $filled))];
    }
}
