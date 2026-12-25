<?php

declare(strict_types=1);

namespace Inferno\Extension;

use Inferno\Database\Connection;
use Inferno\Database\DatabaseException;
use Inferno\Database\Migration;
use Inferno\Database\Schema\Schema;
use Inferno\Kernel\Clock;

/**
 * An extension's migrations (its migrations/ directory, applied in file-name
 * order), recorded in the board's "migrations" table as "<id>:<file name>".
 * Uninstalling undoes them in reverse order.
 */
final readonly class ExtensionMigrator
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
    ) {
    }

    /**
     * Applies the migrations that have not run yet.
     *
     * @return list<string> the file names applied
     */
    public function migrate(Manifest $manifest): array
    {
        $schema = new Schema($this->db);
        $applied = array_flip($this->applied($manifest->id));
        $batch = (int) $this->db->scalar('SELECT COALESCE(MAX(batch), 0) FROM migrations') + 1;
        $ran = [];
        foreach ($this->files($manifest) as $name => $file) {
            if (isset($applied[$name])) {
                continue;
            }
            $this->run($manifest->id, $name, $file, static fn (Migration $m) => $m->up($schema), function () use ($manifest, $name, $batch): void {
                $this->db->insert('migrations', ['name' => $manifest->id . ':' . $name, 'batch' => $batch, 'applied_at' => $this->clock->timestamp()], idColumn: null);
            });
            $ran[] = $name;
        }
        if ($ran !== []) {
            $this->db->refreshStatistics();
        }
        return $ran;
    }

    /**
     * Undoes the applied migrations, the newest first.
     *
     * @return list<string> the file names undone
     */
    public function rollback(Manifest $manifest): array
    {
        $schema = new Schema($this->db);
        $files = $this->files($manifest);
        $undone = [];
        foreach (array_reverse($this->applied($manifest->id)) as $name) {
            $file = $files[$name] ?? null;
            if ($file === null) {
                // The file is gone: nothing to undo with, only the record to remove.
                $this->forget($manifest->id, $name);
                continue;
            }
            $this->run($manifest->id, $name, $file, static fn (Migration $m) => $m->down($schema), function () use ($manifest, $name): void {
                $this->forget($manifest->id, $name);
            });
            $undone[] = $name;
        }
        return $undone;
    }

    /**
     * @return list<string> the file names of the extension's applied migrations, oldest first
     */
    public function applied(string $id): array
    {
        $prefix = $id . ':';
        // Ids hold no "%" or "_", so the prefix needs no escaping in LIKE.
        $names = $this->db->column('SELECT name FROM migrations WHERE name LIKE ?', [$prefix . '%']);
        $names = array_values(array_filter(array_map(static fn (mixed $name): string => (string) $name, $names), static fn (string $name): bool => str_starts_with($name, $prefix)));
        $names = array_map(static fn (string $name): string => substr($name, strlen($prefix)), $names);
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * @return list<string> the file names of migrations not applied yet
     */
    public function pending(Manifest $manifest): array
    {
        return array_values(array_diff(array_keys($this->files($manifest)), $this->applied($manifest->id)));
    }

    /** Removes the records of an extension's migrations (one, or all of them) without undoing anything. */
    public function forget(string $id, ?string $name = null): int
    {
        if ($name !== null) {
            return $this->db->delete('migrations', ['name' => $id . ':' . $name]);
        }
        $count = 0;
        foreach ($this->applied($id) as $applied) {
            $count += $this->db->delete('migrations', ['name' => $id . ':' . $applied]);
        }
        return $count;
    }

    /**
     * @return array<string, string> file name => path, in the order they apply
     */
    private function files(Manifest $manifest): array
    {
        $files = [];
        foreach (glob($manifest->path('migrations') . '/*.php') ?: [] as $file) {
            $files[basename($file, '.php')] = $file;
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /**
     * @param \Closure(Migration): void $step
     * @param \Closure(): void $record
     */
    private function run(string $id, string $name, string $file, \Closure $step, \Closure $record): void
    {
        $migration = require $file;
        if (!$migration instanceof Migration) {
            throw new DatabaseException("The migration {$id}:{$name} must return a Migration.");
        }
        // PostgreSQL and SQLite change their schema in transactions; MySQL commits on its own.
        $transactional = $this->db->driver() !== 'mysql';
        if ($transactional) {
            $this->db->begin();
        }
        try {
            $step($migration);
            $record();
            if ($transactional) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($transactional) {
                $this->db->rollBack();
            }
            throw new DatabaseException("The migration {$id}:{$name} failed: {$e->getMessage()}", 0, $e);
        }
    }
}
