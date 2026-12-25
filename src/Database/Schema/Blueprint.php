<?php

declare(strict_types=1);

namespace Inferno\Database\Schema;

use LogicException;

/**
 * Engine-neutral table definition. Dialects translate it into DDL.
 */
final class Blueprint
{
    /** @var list<Column> */
    public private(set) array $columns = [];
    /** @var list<Index> */
    public private(set) array $indexes = [];
    /** @var list<string> */
    public private(set) array $primaryKey = [];

    public function __construct(public readonly string $table)
    {
    }

    public function id(string $name = 'id'): Column
    {
        if ($this->primaryKey !== []) {
            throw new LogicException("Table {$this->table} already has a primary key.");
        }
        $this->primaryKey = [$name];
        return $this->add(new Column($name, ColumnType::Id));
    }

    public function smallInteger(string $name): Column
    {
        return $this->add(new Column($name, ColumnType::SmallInteger));
    }

    public function integer(string $name): Column
    {
        return $this->add(new Column($name, ColumnType::Integer));
    }

    public function bigInteger(string $name): Column
    {
        return $this->add(new Column($name, ColumnType::BigInteger));
    }

    /** Unix timestamp (seconds); 64-bit to be safe beyond 2038. */
    public function timestamp(string $name): Column
    {
        return $this->add(new Column($name, ColumnType::BigInteger));
    }

    public function boolean(string $name): Column
    {
        return $this->add(new Column($name, ColumnType::Boolean))->default(false);
    }

    public function string(string $name, int $length = 255): Column
    {
        if ($length < 1 || $length > 1000) {
            throw new LogicException('String columns must be between 1 and 1000 characters; use text().');
        }
        return $this->add(new Column($name, ColumnType::String, $length));
    }

    public function text(string $name): Column
    {
        return $this->add(new Column($name, ColumnType::Text));
    }

    public function longText(string $name): Column
    {
        return $this->add(new Column($name, ColumnType::LongText));
    }

    public function float(string $name): Column
    {
        return $this->add(new Column($name, ColumnType::Float));
    }

    /**
     * @param list<string>|string $columns
     */
    public function primary(array|string $columns): void
    {
        if ($this->primaryKey !== []) {
            throw new LogicException("Table {$this->table} already has a primary key.");
        }
        $this->primaryKey = (array) $columns;
    }

    /**
     * @param list<string>|string $columns
     */
    public function index(array|string $columns, ?string $name = null): void
    {
        $columns = (array) $columns;
        $this->indexes[] = new Index($name ?? $this->indexName($columns, 'idx'), $columns, false);
    }

    /**
     * @param list<string>|string $columns
     */
    public function unique(array|string $columns, ?string $name = null): void
    {
        $columns = (array) $columns;
        $this->indexes[] = new Index($name ?? $this->indexName($columns, 'uniq'), $columns, true);
    }

    private function add(Column $column): Column
    {
        foreach ($this->columns as $existing) {
            if ($existing->name === $column->name) {
                throw new LogicException("Duplicate column {$this->table}.{$column->name}.");
            }
        }
        $this->columns[] = $column;
        return $column;
    }

    /**
     * @param list<string> $columns
     */
    private function indexName(array $columns, string $suffix): string
    {
        $name = $this->table . '_' . implode('_', $columns) . '_' . $suffix;
        return strlen($name) <= 60 ? $name : substr($name, 0, 47) . '_' . substr(md5($name), 0, 12);
    }
}
