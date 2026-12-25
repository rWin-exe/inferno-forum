<?php

declare(strict_types=1);

namespace Inferno\Backup;

use Closure;
use Inferno\Database\Connection;
use Inferno\Kernel\Application;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Paths;
use Inferno\Security\Keyring;
use Inferno\Storage\StorageCopier;
use Inferno\Storage\Stores;
use Inferno\Support\TemporaryFiles;
use Inferno\Support\Value;
use Inferno\System\SystemState;
use RuntimeException;
use ZipArchive;

/**
 * Writes a backup of the board: one ZIP with a manifest, every table as
 * lines of JSON, and the files of attachments, avatars and the board's look.
 * It is read in one consistent snapshot, a block of rows at a time, so the
 * board can keep running and memory stays small. Nothing of the
 * configuration (passwords, the application key) is in it.
 *
 * A backup restores into any of the three databases, which is also how a
 * board moves from SQLite to PostgreSQL or MariaDB.
 */
final readonly class BackupWriter
{
    public const int FORMAT = 1;

    /**
     * Tables that are not backed up: the search index (rebuilt after a
     * restore), the list of migrations (the restore writes its own), and
     * what lives only for a while (sessions, so that a stolen backup signs
     * nobody in; limits on how often; who is online).
     */
    public const array SKIPPED = ['search_index', 'migrations', 'sessions', 'rate_limits', 'visitor_activity', 'leases'];

    /** The last backup, kept for the system page. */
    public const string STATE = 'backup.last';

    /** Below storage/: where files get a second name while a backup is made. */
    public const string LINKS = 'backup-links';

    private const int BLOCK = 1000;

    public function __construct(
        private Connection $db,
        private Stores $stores,
        private StorageCopier $files,
        private Keyring $keyring,
        private SystemState $state,
        private Clock $clock,
        private Paths $paths,
    ) {
    }

    /**
     * @param (Closure(string $what, int $count): void)|null $progress told about each table and the files
     * @return array{tables: int, rows: int, files: int, missing: int, bytes: int}
     */
    public function write(string $target, bool $withFiles = true, ?string $passphrase = null, ?Closure $progress = null): array
    {
        $temporary = new TemporaryFiles();
        $links = new FileLinks($this->paths->storage(self::LINKS));
        $zip = new ZipArchive();
        try {
            // Under its own name only once it is complete.
            $path = $temporary->begin($target . '.part');
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException("{$target} cannot be written.");
            }
            $summary = $this->fill($zip, $temporary, $links, $withFiles, $progress);
            if (!$zip->close()) {
                throw new RuntimeException("{$target} could not be written completely.");
            }
            $encrypted = $passphrase !== null && $passphrase !== '';
            if ($encrypted) {
                $sealed = $temporary->begin($target . '.enc.part');
                BackupCrypto::encrypt($path, $sealed, $passphrase);
                $path = $sealed;
            }
            if (!rename($path, $target)) {
                throw new RuntimeException("{$target} could not be written.");
            }
        } finally {
            // Everything in them is in plain text: nothing stays behind, least of all when the disk is full.
            $temporary->remove($zip);
            $links->release();
        }
        $size = filesize($target) ?: 0;
        $this->state->set(self::STATE, self::json([
            'at' => $this->clock->timestamp(),
            'size' => $size,
            'files' => $withFiles,
            'encrypted' => $encrypted,
        ]));
        return [...$summary, 'bytes' => $size];
    }

    /**
     * Puts the tables and files into the archive, which reads them when it is closed.
     *
     * @param (Closure(string $what, int $count): void)|null $progress
     * @return array{tables: int, rows: int, files: int, missing: int}
     */
    private function fill(ZipArchive $zip, TemporaryFiles $temporary, FileLinks $links, bool $withFiles, ?Closure $progress): array
    {
        $catalog = new TableCatalog($this->db);
        $tables = [];
        $rows = 0;
        $fileList = [];
        $missing = 0;
        $bytes = 0;

        $this->beginSnapshot();
        try {
            $migrations = $this->db->strings('SELECT name FROM migrations ORDER BY name');
            foreach ($catalog->tables() as $table) {
                if (in_array($table, self::SKIPPED, true)) {
                    continue;
                }
                $path = $temporary->create('inferno-backup-');
                [$count, $hash, $columns] = $this->dumpTable($catalog, $table, $path);
                $zip->addFile($path, "tables/{$table}.jsonl");
                $tables[$table] = ['rows' => $count, 'sha256' => $hash, 'columns' => $columns];
                $rows += $count;
                $progress?->__invoke($table, $count);
            }
            if ($withFiles) {
                foreach ($this->files->files() as $file) {
                    // The archive reads the files when it is closed, and the board may delete some until then.
                    $store = $this->stores->named($file['store']);
                    $path = $store->localPath($file['key']);
                    $local = $path === null ? null : $links->hold($path);
                    if ($local === null) {
                        $local = $temporary->create('inferno-backup-file-');
                        if (!$store->download($file['key'], $local)) {
                            $missing++;
                            continue;
                        }
                    }
                    $zip->addFile($local, "files/{$file['store']}/{$file['key']}");
                    $fileList[] = $file;
                    $bytes += filesize($local) ?: 0;
                }
                $progress?->__invoke('files', count($fileList));
            }
        } finally {
            $this->endSnapshot();
        }

        $zip->addFromString('files.json', self::json($fileList));
        $zip->addFromString('manifest.json', self::json([
            'format' => self::FORMAT,
            'software' => 'Inferno Forum',
            'version' => Application::VERSION,
            'schema' => Application::SCHEMA,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z', $this->clock->timestamp()),
            'driver' => $this->db->driver(),
            'migrations' => $migrations,
            'tables' => $tables,
            'files' => ['count' => count($fileList), 'bytes' => $bytes, 'missing' => $missing, 'included' => $withFiles],
            // Which application key encrypted the secrets inside (two-step verification, sign-in providers), without the key.
            'key' => self::keyFingerprint($this->keyring),
        ]));
        return ['tables' => count($tables), 'rows' => $rows, 'files' => count($fileList), 'missing' => $missing];
    }

    public static function keyFingerprint(Keyring $keyring): string
    {
        return substr(bin2hex($keyring->mac('backup', 'fingerprint')), 0, 16);
    }

    /**
     * One table into the file $path, a block at a time in primary key order.
     *
     * @return array{0: int, 1: string, 2: list<string>} its rows, its SHA-256 and the columns
     */
    private function dumpTable(TableCatalog $catalog, string $table, string $path): array
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new RuntimeException("{$path} cannot be opened.");
        }
        $quote = $this->db->dialect->quote(...);
        $columns = $catalog->columns($table);
        $key = $catalog->primaryKey($table);
        $select = 'SELECT ' . implode(', ', array_map($quote, $columns)) . ' FROM ' . $quote($table);
        $order = $key === [] ? '' : ' ORDER BY ' . implode(', ', array_map($quote, $key));
        $hash = hash_init('sha256');
        $count = 0;
        try {
            if ($key === []) {
                foreach ($this->db->select($select) as $row) {
                    $count += $this->writeRow($handle, $hash, $row);
                }
            } else {
                $after = null;
                do {
                    // Keyset paging: the rows after the last key seen, also for keys of several columns.
                    $where = $after === null ? '' : ' WHERE (' . implode(', ', array_map($quote, $key)) . ') > (' . implode(', ', array_fill(0, count($key), '?')) . ')';
                    $block = $this->db->select($select . $where . $order . ' LIMIT ' . self::BLOCK, $after ?? []);
                    foreach ($block as $row) {
                        $count += $this->writeRow($handle, $hash, $row);
                    }
                    $last = $block === [] ? null : $block[array_key_last($block)];
                    $after = $last === null ? null : array_map(static fn (string $column): mixed => $last[$column], $key);
                } while (count($block) === self::BLOCK);
            }
        } finally {
            fclose($handle);
        }
        return [$count, hash_final($hash), $columns];
    }

    /**
     * @param resource $handle
     * @param array<string, scalar|null> $row
     */
    private function writeRow(mixed $handle, \HashContext $hash, array $row): int
    {
        foreach ($row as $column => $value) {
            // Text that is not UTF-8 survives JSON only as base64.
            if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
                $row[$column] = ['base64' => base64_encode($value)];
            }
        }
        $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n";
        hash_update($hash, $line);
        fwrite($handle, $line);
        return 1;
    }

    /**
     * One consistent view of all tables while they are read; writers carry
     * on meanwhile.
     */
    private function beginSnapshot(): void
    {
        $pdo = $this->db->pdo();
        if ($pdo instanceof \Pdo\Sqlite && !$this->db->inTransaction()) {
            // A read transaction that does not hold back writers (the board's own begin with the write lock).
            $pdo->setAttribute(\Pdo\Sqlite::ATTR_TRANSACTION_MODE, \Pdo\Sqlite::TRANSACTION_MODE_DEFERRED);
        }
        $first = !$this->db->inTransaction();
        $this->db->begin();
        if ($first && $this->db->driver() === 'pgsql') {
            $this->db->execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        }
    }

    private function endSnapshot(): void
    {
        $this->db->rollBack();
        $pdo = $this->db->pdo();
        if ($pdo instanceof \Pdo\Sqlite && !$this->db->inTransaction()) {
            $pdo->setAttribute(\Pdo\Sqlite::ATTR_TRANSACTION_MODE, \Pdo\Sqlite::TRANSACTION_MODE_IMMEDIATE);
        }
    }

    private static function json(mixed $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
    }
}
