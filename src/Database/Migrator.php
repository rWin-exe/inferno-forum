<?php

declare(strict_types=1);

namespace Inferno\Database;

use Inferno\Database\Schema\Blueprint;
use Inferno\Database\Schema\Schema;
use Inferno\Kernel\Clock;

/**
 * Applies forward-only migrations from database/migrations in file-name
 * order and records them in the "migrations" table.
 */
final class Migrator
{
    public function __construct(
        private readonly Connection $db,
        private readonly string $directory,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param (\Closure(string): void)|null $progress called with each applied migration name
     * @param list<string>|null $only just these (restoring a backup to the schema it was made with)
     * @return list<string> applied migration names
     * @throws DatabaseException when $only names a migration this version does not have
     */
    public function migrate(?\Closure $progress = null, ?array $only = null): array
    {
        $schema = new Schema($this->db);
        $this->ensureRepository($schema);

        $applied = array_flip($this->db->strings('SELECT name FROM migrations'));
        $batch = (int) $this->db->scalar('SELECT COALESCE(MAX(batch), 0) FROM migrations') + 1;
        $ran = [];
        $pending = $this->pending($applied);
        if ($only !== null) {
            $unknown = array_diff($only, array_keys($this->files()));
            if ($unknown !== []) {
                throw new DatabaseException('The backup was made by a newer version (it has the migration ' . reset($unknown) . '). Update the board first.');
            }
            $pending = array_intersect_key($pending, array_flip($only));
        }

        foreach ($pending as $name => $file) {
            $migration = require $file;
            if (!$migration instanceof Migration) {
                throw new DatabaseException("Migration {$name} must return a Migration instance.");
            }

            // PostgreSQL and SQLite have transactional DDL; MySQL commits implicitly.
            $transactional = $this->db->driver() !== 'mysql';
            if ($transactional) {
                $this->db->begin();
            }
            try {
                $migration->up($schema);
                $this->db->insert('migrations', ['name' => $name, 'batch' => $batch, 'applied_at' => $this->clock->timestamp()], idColumn: null);
                if ($transactional) {
                    $this->db->commit();
                }
            } catch (\Throwable $e) {
                if ($transactional) {
                    $this->db->rollBack();
                }
                throw new DatabaseException("Migration {$name} failed: {$e->getMessage()}", 0, $e);
            }

            $ran[] = $name;
            $progress?->__invoke($name);
        }

        if ($ran !== []) {
            $this->db->refreshStatistics();
        }
        return $ran;
    }

    /**
     * @return array<string, bool> migration name => applied
     */
    public function status(): array
    {
        $schema = new Schema($this->db);
        $applied = $schema->hasTable('migrations') ? array_flip($this->db->strings('SELECT name FROM migrations')) : [];
        $status = [];
        foreach ($this->files() as $name => $file) {
            $status[$name] = isset($applied[$name]);
        }
        return $status;
    }

    /**
     * @param array<string, int> $applied
     * @return array<string, string>
     */
    private function pending(array $applied): array
    {
        return array_filter($this->files(), static fn (string $name): bool => !isset($applied[$name]), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return array<string, string> name => path
     */
    private function files(): array
    {
        $files = [];
        foreach (glob($this->directory . '/*.php') ?: [] as $file) {
            $files[basename($file, '.php')] = $file;
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    private function ensureRepository(Schema $schema): void
    {
        if ($schema->hasTable('migrations')) {
            return;
        }
        $schema->create('migrations', static function (Blueprint $t): void {
            $t->string('name', 191);
            $t->integer('batch');
            $t->timestamp('applied_at');
            $t->primary('name');
        });
    }
}
