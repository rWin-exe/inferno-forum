<?php

declare(strict_types=1);

namespace Inferno\Import\Nodebb;

use Closure;
use Inferno\Database\Connection;
use Inferno\Import\ImportException;

/**
 * NodeBB on MongoDB keeps everything in one collection, "objects": an
 * object's fields in one document, and one document per member of a
 * sorted set. `mongoexport --collection=objects` writes it as one JSON
 * document per line. This copies such an export into an SQLite file in
 * the shape of NodeBB's PostgreSQL tables, which SqlStore reads, next to
 * the export (its name with ".inferno.sqlite"). A copy made from the same
 * export (same size and time) is used again, so an import that stopped
 * continues without copying again.
 */
final class MongoExport
{
    private const string SUFFIX = '.inferno.sqlite';
    private const int TRANSACTION = 5000;

    /**
     * @param (Closure(int, bool): void)|null $progress told every 100,000 documents how many there were,
     *        and at the end (true) how many there were in all
     * @param-out bool $reused whether a copy made before was used
     * @return string the copy's path
     * @throws ImportException when the file cannot be read or is not such an export
     */
    public static function convert(string $file, ?Closure $progress = null, ?bool &$reused = null): string
    {
        $reused = false;
        if (!is_file($file) || !is_readable($file)) {
            throw new ImportException("The MongoDB export {$file} cannot be read.");
        }
        $copy = $file . self::SUFFIX;
        $stamp = filesize($file) . ':' . filemtime($file);
        if (is_file($copy) && self::stampOf($copy) === $stamp) {
            $reused = true;
            return $copy;
        }
        $partial = $copy . '.part';
        foreach ([$copy, $partial] as $old) {
            if (is_file($old) && !unlink($old)) {
                throw new ImportException("The old copy {$old} cannot be replaced.");
            }
        }
        $input = fopen($file, 'rb');
        if ($input === false) {
            throw new ImportException("The MongoDB export {$file} cannot be read.");
        }
        try {
            $db = Connection::fromConfig(['driver' => 'sqlite', 'database' => $partial]);
        } catch (\Throwable $e) {
            fclose($input);
            throw new ImportException("A copy of the export cannot be written next to it ({$partial}): {$e->getMessage()}", 0, $e);
        }
        try {
            self::copy($input, $db, $progress);
            $db->execute('CREATE TABLE inferno_export (stamp TEXT NOT NULL)');
            $db->insert('inferno_export', ['stamp' => $stamp], idColumn: null);
        } catch (\Throwable $e) {
            unset($db);
            @unlink($partial);
            throw $e instanceof ImportException ? $e : new ImportException('The MongoDB export cannot be copied: ' . $e->getMessage(), 0, $e);
        } finally {
            fclose($input);
        }
        unset($db);
        if (!rename($partial, $copy)) {
            throw new ImportException("The copy {$partial} cannot be renamed to {$copy}.");
        }
        return $copy;
    }

    /** Removes the copy of an export (and SQLite's files beside it) once the import is done. */
    public static function removeCopy(string $copy): void
    {
        if (!str_ends_with($copy, self::SUFFIX)) {
            return;
        }
        foreach ([$copy, $copy . '-wal', $copy . '-shm'] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * @param resource $input
     * @param (Closure(int, bool): void)|null $progress
     */
    private static function copy($input, Connection $db, ?Closure $progress): void
    {
        $pdo = $db->pdo();
        // A copy that fails is thrown away, so it needs no journal. (exec(): these answer with a row.)
        $pdo->exec('PRAGMA journal_mode = OFF');
        $pdo->exec('PRAGMA synchronous = OFF');
        $db->execute('CREATE TABLE legacy_hash (_key TEXT NOT NULL PRIMARY KEY, data TEXT NOT NULL)');
        $db->execute('CREATE TABLE legacy_zset (_key TEXT NOT NULL, value TEXT NOT NULL, score REAL NOT NULL, PRIMARY KEY (_key, value))');
        $db->execute('CREATE TABLE legacy_set (_key TEXT NOT NULL, member TEXT NOT NULL, PRIMARY KEY (_key, member))');
        $db->execute('CREATE TABLE legacy_string (_key TEXT NOT NULL PRIMARY KEY, data TEXT NOT NULL)');
        $statements = [
            'hash' => $pdo->prepare('INSERT OR REPLACE INTO legacy_hash (_key, data) VALUES (?, ?)'),
            'zset' => $pdo->prepare('INSERT OR REPLACE INTO legacy_zset (_key, value, score) VALUES (?, ?, ?)'),
            'set' => $pdo->prepare('INSERT OR IGNORE INTO legacy_set (_key, member) VALUES (?, ?)'),
            'string' => $pdo->prepare('INSERT OR REPLACE INTO legacy_string (_key, data) VALUES (?, ?)'),
        ];

        $line = 0;
        $documents = 0;
        $pdo->beginTransaction();
        while (($text = fgets($input)) !== false) {
            $line++;
            $text = trim($text);
            if ($text === '') {
                continue;
            }
            if ($documents === 0 && str_starts_with($text, '[')) {
                throw new ImportException('The export is one JSON array (mongoexport --jsonArray); export without --jsonArray, one document per line.');
            }
            try {
                $document = json_decode($text, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (\JsonException $e) {
                throw new ImportException("Line {$line} of the export is not a JSON document: {$e->getMessage()}", 0, $e);
            }
            if (!is_array($document) || !is_string($document['_key'] ?? null)) {
                continue;
            }
            self::write($statements, $document);
            if (++$documents % self::TRANSACTION === 0) {
                $pdo->commit();
                $pdo->beginTransaction();
            }
            if ($progress !== null && $documents % 100_000 === 0) {
                $progress($documents, false);
            }
        }
        $pdo->commit();
        if ($documents === 0) {
            throw new ImportException('The export holds no NodeBB objects. Export the "objects" collection of NodeBB\'s database.');
        }
        if ($progress !== null) {
            $progress($documents, true);
        }
    }

    /**
     * One document, as NodeBB tells its kinds apart: a sorted set's member has
     * exactly _key, value and score; a set _key and members; a plain value
     * _key and data; anything else is an object (a list, _key and array, is
     * not needed).
     *
     * @param array{hash: \PDOStatement, zset: \PDOStatement, set: \PDOStatement, string: \PDOStatement} $statements
     * @param array<mixed> $document
     */
    private static function write(array $statements, array $document): void
    {
        $key = Values::text($document['_key']);
        unset($document['_id'], $document['expireAt'], $document['_key']);
        $fields = array_keys($document);
        sort($fields);
        switch ($fields) {
            case ['score', 'value']:
                $score = Values::scalar($document['score']);
                $statements['zset']->execute([$key, Values::text($document['value']), is_numeric($score) ? (float) $score : 0.0]);
                return;
            case ['members']:
                foreach (is_array($document['members']) ? $document['members'] : [] as $member) {
                    $statements['set']->execute([$key, Values::text($member)]);
                }
                return;
            case ['data']:
                $statements['string']->execute([$key, Values::text($document['data'])]);
                return;
            case ['array']:
                return;
        }
        $object = [];
        foreach ($document as $field => $value) {
            // MongoDB cannot keep "." in a field's name; NodeBB writes U+FF0E in its place.
            $object[str_replace("\u{FF0E}", '.', (string) $field)] = Values::text($value);
        }
        $statements['hash']->execute([$key, json_encode($object, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
    }

    private static function stampOf(string $copy): ?string
    {
        try {
            $value = Connection::fromConfig(['driver' => 'sqlite', 'database' => $copy])->scalar('SELECT stamp FROM inferno_export');
        } catch (\Throwable) {
            return null;
        }
        return is_string($value) ? $value : null;
    }
}
