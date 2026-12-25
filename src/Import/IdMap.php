<?php

declare(strict_types=1);

namespace Inferno\Import;

use Inferno\Database\Connection;

/**
 * Old ids of an import source and the ids they became on this board
 * (table import_map). Lookups are cached for the length of the import, up
 * to a limit per kind, so very large boards do not run out of memory.
 */
final class IdMap
{
    private const int CACHE_LIMIT = 250_000;

    /** @var array<string, array<int, int>> */
    private array $cache = [];
    /** @var array<string, bool> kinds whose every entry is in the cache */
    private array $complete = [];

    public function __construct(private readonly Connection $db, public readonly string $source)
    {
    }

    public function get(string $type, int $oldId): ?int
    {
        return $this->many($type, [$oldId])[$oldId] ?? null;
    }

    /**
     * @param list<int> $oldIds
     * @return array<int, int> old id => new id, for those that were imported
     */
    public function many(string $type, array $oldIds): array
    {
        $found = [];
        $missing = [];
        foreach (array_unique($oldIds) as $oldId) {
            if (isset($this->cache[$type][$oldId])) {
                $found[$oldId] = $this->cache[$type][$oldId];
            } elseif (!($this->complete[$type] ?? false)) {
                $missing[] = $oldId;
            }
        }
        foreach (array_chunk($missing, 500) as $chunk) {
            foreach ($this->db->select('SELECT old_id, new_id FROM import_map WHERE source = ? AND content_type = ? AND old_id IN (?)', [$this->source, $type, $chunk]) as $row) {
                $found[(int) $row['old_id']] = (int) $row['new_id'];
                $this->remember($type, (int) $row['old_id'], (int) $row['new_id']);
            }
        }
        return $found;
    }

    /** Loads every entry of a kind at once (members, forums), so later lookups need no query. */
    public function preload(string $type): void
    {
        $count = (int) $this->db->scalar('SELECT COUNT(*) FROM import_map WHERE source = ? AND content_type = ?', [$this->source, $type]);
        if ($count > self::CACHE_LIMIT) {
            return;
        }
        foreach ($this->db->select('SELECT old_id, new_id FROM import_map WHERE source = ? AND content_type = ?', [$this->source, $type]) as $row) {
            $this->cache[$type][(int) $row['old_id']] = (int) $row['new_id'];
        }
        $this->complete[$type] = true;
    }

    public function set(string $type, int $oldId, int $newId): void
    {
        $this->setMany($type, [$oldId => $newId]);
    }

    /**
     * @param array<int, int> $pairs old id => new id
     */
    public function setMany(string $type, array $pairs): void
    {
        $rows = [];
        foreach ($pairs as $oldId => $newId) {
            $rows[] = ['source' => $this->source, 'content_type' => $type, 'old_id' => $oldId, 'new_id' => $newId];
            $this->remember($type, $oldId, $newId);
        }
        if ($rows !== []) {
            $this->db->insertMany('import_map', $rows);
        }
    }

    public function count(string $type): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM import_map WHERE source = ? AND content_type = ?', [$this->source, $type]);
    }

    /** The highest old id imported of a kind: steps continue after it. */
    public function last(string $type): int
    {
        return (int) $this->db->scalar('SELECT COALESCE(MAX(old_id), 0) FROM import_map WHERE source = ? AND content_type = ?', [$this->source, $type]);
    }

    private function remember(string $type, int $oldId, int $newId): void
    {
        if (count($this->cache[$type] ?? []) < self::CACHE_LIMIT || isset($this->cache[$type][$oldId])) {
            $this->cache[$type][$oldId] = $newId;
        } else {
            $this->complete[$type] = false;
        }
    }
}
