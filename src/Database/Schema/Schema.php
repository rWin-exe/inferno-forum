<?php

declare(strict_types=1);

namespace Inferno\Database\Schema;

use Closure;
use Inferno\Database\Connection;
use Inferno\Database\Dialect\Dialect;

final class Schema
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function dialect(): Dialect
    {
        return $this->db->dialect;
    }

    public function connection(): Connection
    {
        return $this->db;
    }

    /**
     * @param Closure(Blueprint): void $definition
     */
    public function create(string $table, Closure $definition): void
    {
        $blueprint = new Blueprint($table);
        $definition($blueprint);
        foreach ($this->db->dialect->createTable($blueprint) as $statement) {
            $this->db->execute($statement);
        }
    }

    /**
     * Adds columns (and indexes) to an existing table.
     *
     * @param Closure(Blueprint): void $definition
     */
    public function alter(string $table, Closure $definition): void
    {
        $blueprint = new Blueprint($table);
        $definition($blueprint);
        foreach ($blueprint->columns as $column) {
            $this->db->execute($this->db->dialect->addColumn($table, $column));
        }
        foreach ($blueprint->indexes as $index) {
            $this->db->execute($this->db->dialect->createIndex($table, $index));
        }
    }

    /**
     * Drops an index that a migration created for these columns under its
     * own name (see Blueprint::index()).
     *
     * @param list<string>|string $columns
     */
    public function dropIndex(string $table, array|string $columns): void
    {
        $blueprint = new Blueprint($table);
        $blueprint->index($columns);
        $this->db->execute($this->db->dialect->dropIndex($table, $blueprint->indexes[0]->name));
    }

    /**
     * Standard ALTER TABLE … DROP COLUMN (SQLite 3.35+, PostgreSQL, MySQL/MariaDB).
     * The column must not be part of an index or constraint.
     */
    public function dropColumn(string $table, string $column): void
    {
        $this->db->execute(sprintf('ALTER TABLE %s DROP COLUMN %s', $this->db->dialect->quote($table), $this->db->dialect->quote($column)));
    }

    public function drop(string $table): void
    {
        $this->db->execute('DROP TABLE ' . $this->db->dialect->quote($table));
    }

    public function dropIfExists(string $table): void
    {
        $this->db->execute('DROP TABLE IF EXISTS ' . $this->db->dialect->quote($table));
    }

    public function hasTable(string $table): bool
    {
        return $this->db->scalar($this->db->dialect->hasTableQuery(), [$table]) !== null;
    }

    public function raw(string $sql): void
    {
        $this->db->execute($sql);
    }
}
