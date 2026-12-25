<?php

declare(strict_types=1);

namespace Inferno\Backup;

use Inferno\Database\Connection;
use Inferno\Support\Value;

/**
 * The board's tables as the database itself describes them, on each of the
 * three databases: their names, their columns in order (without columns the
 * database computes itself), and their primary keys.
 */
final readonly class TableCatalog
{
    public function __construct(private Connection $db)
    {
    }

    /**
     * Every table, without the database's own and without the full-text
     * search tables of SQLite, which are built from search_index.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        $names = match ($this->db->driver()) {
            'sqlite' => $this->db->strings("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' AND name NOT LIKE 'search\\_fts%' ESCAPE '\\' ORDER BY name"),
            'pgsql' => $this->db->strings('SELECT tablename FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename'),
            default => $this->db->strings('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = ? ORDER BY table_name', ['BASE TABLE']),
        };
        return $names;
    }

    /**
     * The columns that hold data, in their order: not those the database
     * computes (the search vector of PostgreSQL).
     *
     * @return list<string>
     */
    public function columns(string $table): array
    {
        return match ($this->db->driver()) {
            'sqlite' => array_map(
                static fn (array $row): string => Value::string($row['name']),
                $this->db->select('PRAGMA table_info(' . $this->db->dialect->quote($table) . ')'),
            ),
            'pgsql' => $this->db->strings(
                "SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND is_generated = 'NEVER' ORDER BY ordinal_position",
                [$table],
            ),
            default => $this->db->strings(
                "SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND extra NOT LIKE '%GENERATED%' ORDER BY ordinal_position",
                [$table],
            ),
        };
    }

    /**
     * The primary key's columns in key order; [] for a table without one.
     *
     * @return list<string>
     */
    public function primaryKey(string $table): array
    {
        if ($this->db->driver() === 'sqlite') {
            $columns = array_filter($this->db->select('PRAGMA table_info(' . $this->db->dialect->quote($table) . ')'), static fn (array $row): bool => Value::int($row['pk']) > 0);
            usort($columns, static fn (array $a, array $b): int => Value::int($a['pk']) <=> Value::int($b['pk']));
            return array_map(static fn (array $row): string => Value::string($row['name']), $columns);
        }
        if ($this->db->driver() === 'pgsql') {
            return $this->db->strings(
                'SELECT a.attname FROM pg_index i
                 JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = ANY(i.indkey)
                 WHERE i.indrelid = ?::regclass AND i.indisprimary
                 ORDER BY array_position(i.indkey, a.attnum)',
                [$table],
            );
        }
        return $this->db->strings(
            "SELECT column_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND table_name = ? AND constraint_name = 'PRIMARY' ORDER BY ordinal_position",
            [$table],
        );
    }

    /** Whether the database counts the table's id up by itself (not a name used as the id). */
    public function hasCounter(string $table): bool
    {
        return match ($this->db->driver()) {
            'pgsql' => $this->db->scalar('SELECT pg_get_serial_sequence(?, ?)', [$table, 'id']) !== null,
            'mysql' => $this->db->scalar(
                "SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = 'id' AND extra LIKE '%auto_increment%'",
                [$table],
            ) !== null,
            default => $this->primaryKey($table) === ['id'],
        };
    }

    /** Removes a table, with whatever depends on it. */
    public function drop(string $table): void
    {
        $quoted = $this->db->dialect->quote($table);
        $this->db->execute(match ($this->db->driver()) {
            'pgsql' => "DROP TABLE IF EXISTS {$quoted} CASCADE",
            default => "DROP TABLE IF EXISTS {$quoted}",
        });
    }
}
