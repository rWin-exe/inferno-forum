<?php

declare(strict_types=1);

namespace Inferno\Backup;

use Closure;
use Inferno\Admin\Maintenance;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Database\Migrator;
use Inferno\Extension\ExtensionMigrator;
use Inferno\Extension\ExtensionRegistry;
use Inferno\Extension\InvalidManifest;
use Inferno\Extension\Manifest;
use Inferno\Permission\PermissionService;
use Inferno\Security\Keyring;
use Inferno\Storage\Stores;
use Inferno\Support\TemporaryFiles;
use Inferno\Support\Value;
use RuntimeException;
use ZipArchive;

/**
 * Restores a backup into the board's database, which must be empty (or is
 * emptied with $force): the tables are made by the migrations the backup
 * was taken with, filled with its rows, and brought up to date by the
 * migrations it did not have yet. The database may be another kind than the
 * backup's: this is how a board moves between SQLite, PostgreSQL and MariaDB.
 */
final readonly class BackupRestorer
{
    private const int BLOCK = 200;

    public function __construct(
        private Connection $db,
        private Migrator $migrator,
        private Stores $stores,
        private Keyring $keyring,
        private PermissionService $permissions,
        private Maintenance $maintenance,
        private Cache $cache,
        private ExtensionRegistry $extensions,
        private ExtensionMigrator $extensionMigrator,
    ) {
    }

    /**
     * @param (Closure(string $what, int $count): void)|null $progress
     * @return array{tables: int, rows: int, files: int, migrated: list<string>, warnings: list<string>}
     */
    public function restore(string $file, ?string $passphrase = null, bool $force = false, ?Closure $progress = null): array
    {
        $temporary = new TemporaryFiles();
        try {
            if (BackupCrypto::isEncrypted($file)) {
                if ($passphrase === null || $passphrase === '') {
                    throw new RuntimeException('This backup is encrypted: give its passphrase.');
                }
                $decrypted = $temporary->create('inferno-restore-');
                BackupCrypto::decrypt($file, $decrypted, $passphrase);
                $file = $decrypted;
            }
            return $this->restoreZip($file, $force, $progress ?? static function (): void {
            });
        } finally {
            // Also what could be decrypted of a file that turned out to be damaged.
            $temporary->remove();
        }
    }

    /**
     * @param Closure(string, int): void $progress
     * @return array{tables: int, rows: int, files: int, migrated: list<string>, warnings: list<string>}
     */
    private function restoreZip(string $path, bool $force, Closure $progress): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('This is not a backup of Inferno Forum.');
        }
        try {
            $manifest = Value::map(json_decode((string) $zip->getFromName('manifest.json'), true));
            if (Value::int($manifest['format'] ?? null) !== BackupWriter::FORMAT || Value::string($manifest['software'] ?? null) !== 'Inferno Forum') {
                throw new RuntimeException('This is not a backup of Inferno Forum, or one of a format this version does not know.');
            }
            $warnings = [];
            if (Value::string($manifest['key'] ?? null) !== BackupWriter::keyFingerprint($this->keyring)) {
                $warnings[] = 'The backup was made with another application key (app.key): members must set up two-step verification again, and sign-in providers need their secrets again, unless you use that key.';
            }

            $catalog = new TableCatalog($this->db);
            $existing = $catalog->tables();
            if ($existing !== [] && !$force) {
                throw new RuntimeException('The database is not empty. Restore into an empty database, or pass --force to replace everything in it.');
            }
            foreach ($existing as $table) {
                $catalog->drop($table);
            }
            if ($this->db->driver() === 'sqlite') {
                // The full-text tables of SQLite are not listed with the others.
                foreach ($this->db->strings("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'search\\_fts%' ESCAPE '\\'") as $table) {
                    $catalog->drop($table);
                }
            }

            // The tables as the backup knew them: its migrations, and those of its extensions that are here.
            $backupMigrations = Value::strings($manifest['migrations'] ?? null);
            $this->migrator->migrate(only: array_values(array_filter($backupMigrations, static fn (string $name): bool => !str_contains($name, ':'))));
            // Extensions make their tables as the version here has them.
            $extensionIds = array_values(array_unique(array_map(static fn (string $name): string => strstr($name, ':', true) ?: '', array_filter($backupMigrations, static fn (string $name): bool => str_contains($name, ':')))));
            foreach ($extensionIds as $id) {
                try {
                    $this->extensionMigrator->migrate(Manifest::load($this->extensions->directory($id), $id));
                } catch (InvalidManifest) {
                    $warnings[] = "The extension {$id} is not here (or broken): its tables are not restored. Put it back and restore again.";
                }
            }

            $tables = Value::map($manifest['tables'] ?? null);
            $here = array_flip($catalog->tables());
            $rows = 0;
            foreach ($tables as $table => $about) {
                $table = (string) $table;
                $expected = Value::int(Value::map($about)['rows'] ?? null);
                if (!isset($here[$table])) {
                    $warnings[] = "The table {$table} ({$expected} rows) is not restored: no migration here makes it (an extension that is not installed?).";
                    continue;
                }
                $loaded = $this->loadTable($zip, $catalog, $table, Value::string(Value::map($about)['sha256'] ?? null));
                if ($loaded !== $expected) {
                    throw new RuntimeException("The table {$table} has {$loaded} rows instead of {$expected}: the backup is damaged.");
                }
                $rows += $loaded;
                $progress($table, $loaded);
            }

            // Then up to date: what this version adds to the backup's schema.
            $migrated = $this->migrator->migrate();

            $files = $this->restoreFiles($zip);
            $progress('files', $files);

            $this->permissions->rebuildAll();
            $this->maintenance->rebuildSearch();
            $this->cache->clear();
            $this->maintenance->lookAtTables();
            return ['tables' => count($tables), 'rows' => $rows, 'files' => $files, 'migrated' => $migrated, 'warnings' => $warnings];
        } finally {
            $zip->close();
        }
    }

    /**
     * Replaces the rows the migrations may have put in a table with the
     * backup's, and lets the table's counter continue after them.
     */
    private function loadTable(ZipArchive $zip, TableCatalog $catalog, string $table, string $sha256): int
    {
        $stream = $zip->getStream("tables/{$table}.jsonl");
        if ($stream === false) {
            throw new RuntimeException("The backup has no rows for {$table}.");
        }
        $columns = array_flip($catalog->columns($table));
        $hash = hash_init('sha256');
        $this->db->execute('DELETE FROM ' . $this->db->dialect->quote($table));
        $count = 0;
        $block = [];
        try {
            while (($line = fgets($stream)) !== false) {
                hash_update($hash, $line);
                $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($row)) {
                    continue;
                }
                $values = [];
                foreach ($row as $column => $value) {
                    // Columns this version no longer has are left out; new ones take their default.
                    if (isset($columns[$column])) {
                        $values[(string) $column] = is_array($value) && isset($value['base64']) && is_string($value['base64']) ? base64_decode($value['base64'], true) : $value;
                    }
                }
                $block[] = $values;
                $count++;
                if (count($block) === self::BLOCK) {
                    $this->insert($table, $block);
                    $block = [];
                }
            }
            $this->insert($table, $block);
        } finally {
            fclose($stream);
        }
        if ($sha256 !== '' && !hash_equals($sha256, hash_final($hash))) {
            throw new RuntimeException("The rows of {$table} do not match their checksum: the backup is damaged.");
        }
        if (isset($columns['id']) && $catalog->hasCounter($table)) {
            $reset = $this->db->dialect->resetIdentity($table);
            if ($reset !== null) {
                $this->db->execute($reset);
            }
        }
        return $count;
    }

    /**
     * Rows of one block share their columns (a table's rows are all written alike).
     *
     * @param list<array<string, mixed>> $rows
     */
    private function insert(string $table, array $rows): void
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[implode(',', array_keys($row))][] = $row;
        }
        foreach ($groups as $group) {
            $this->db->insertMany($table, $group, self::BLOCK);
        }
    }

    private function restoreFiles(ZipArchive $zip): int
    {
        $list = json_decode((string) $zip->getFromName('files.json'), true);
        $count = 0;
        foreach (is_array($list) ? $list : [] as $file) {
            $file = Value::map($file);
            $store = Value::string($file['store'] ?? null);
            $key = Value::string($file['key'] ?? null);
            $stream = $store === '' || $key === '' ? false : $zip->getStream("files/{$store}/{$key}");
            if ($stream === false) {
                continue;
            }
            // Through a temporary file, so that a large attachment never has to fit in memory.
            $local = tempnam(sys_get_temp_dir(), 'inferno-restore-file-');
            $handle = $local === false ? false : fopen($local, 'wb');
            if ($local === false || $handle === false) {
                fclose($stream);
                throw new RuntimeException('A temporary file for the restore could not be created.');
            }
            try {
                stream_copy_to_stream($stream, $handle);
                fclose($handle);
                $this->stores->named($store)->put($key, $local, Value::string($file['type'] ?? null, 'application/octet-stream'));
            } finally {
                fclose($stream);
                @unlink($local);
            }
            $count++;
        }
        return $count;
    }
}
