<?php

declare(strict_types=1);

namespace Inferno\Database\Dialect;

use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Column;
use Inferno\Database\Schema\Index;

/**
 * Everything that differs between SQLite, MySQL/MariaDB and PostgreSQL.
 * Application queries are written in the common SQL subset; the few
 * engine-specific constructs are generated here.
 */
interface Dialect
{
    /** "sqlite", "mysql" or "pgsql". */
    public function name(): string;

    public function quote(string $identifier): string;

    /**
     * @return list<string> statements run once after connecting
     */
    public function connectionStatements(): array;

    /**
     * @return list<string>
     */
    public function createTable(Blueprint $table): array;

    public function addColumn(string $table, Column $column): string;

    public function createIndex(string $table, Index $index): string;

    public function dropIndex(string $table, string $name): string;

    public function hasTableQuery(): string;

    /**
     * @param list<string> $columns
     * @param list<string> $conflict
     * @param list<string> $update
     */
    public function upsert(string $table, array $columns, array $conflict, array $update): string;

    /**
     * @param list<string> $columns
     * @param list<string> $conflict
     */
    public function insertIgnore(string $table, array $columns, array $conflict): string;

    /**
     * Statement that re-synchronises an identity sequence after rows were
     * inserted with explicit ids, or null when the engine does this itself.
     */
    public function resetIdentity(string $table, string $column = 'id'): ?string;

    /**
     * Statements that tell the query planner how large the tables are, where
     * the engine does not see to it by itself.
     *
     * @param list<string> $filled tables to look at in any case, as after
     *        filling them: until then every engine takes them for as small as
     *        they were
     * @return list<string>
     */
    public function statisticsStatements(array $filled = []): array;

    /** Case-insensitive LIKE operator. */
    public function iLike(): string;

    /**
     * Appended to a SELECT within a transaction: nobody else changes the
     * rows it returned until the transaction ends, and the rows are read as
     * they are now. Empty where a transaction already locks the database.
     */
    public function lockRows(): string;

    /** Random ordering expression. */
    public function random(): string;
}
