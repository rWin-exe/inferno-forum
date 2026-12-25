<?php

declare(strict_types=1);

namespace Inferno\Import\Nodebb;

use Inferno\Database\Connection;
use Override;

/**
 * NodeBB's data in its PostgreSQL tables (legacy_hash, legacy_zset,
 * legacy_set, legacy_string), or in the SQLite copy of a MongoDB export
 * that MongoExport writes in the same shape.
 */
final readonly class SqlStore implements NodebbStore
{
    private const int CHUNK = 500;

    public function __construct(private Connection $db, private string $label)
    {
    }

    #[Override]
    public function hashes(array $keys): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($keys)), self::CHUNK) as $chunk) {
            foreach ($this->db->select('SELECT _key, data FROM legacy_hash WHERE _key IN (?)', [$chunk]) as $row) {
                $data = json_decode((string) $row['data'], true);
                $found[(string) $row['_key']] = is_array($data) ? Values::fields($data) : [];
            }
        }
        return $found;
    }

    #[Override]
    public function sorted(array $keys): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($keys)), self::CHUNK) as $chunk) {
            foreach ($this->db->select('SELECT _key, value, score FROM legacy_zset WHERE _key IN (?) ORDER BY _key, score, value', [$chunk]) as $row) {
                $found[(string) $row['_key']][] = [(string) $row['value'], (float) $row['score']];
            }
        }
        return $found;
    }

    #[Override]
    public function members(array $keys): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($keys)), self::CHUNK) as $chunk) {
            foreach ($this->db->select('SELECT _key, member FROM legacy_set WHERE _key IN (?) ORDER BY _key, member', [$chunk]) as $row) {
                $found[(string) $row['_key']][] = (string) $row['member'];
            }
            foreach ($this->db->select('SELECT _key, value FROM legacy_zset WHERE _key IN (?) ORDER BY _key, score, value', [$chunk]) as $row) {
                $found[(string) $row['_key']][] = (string) $row['value'];
            }
        }
        return $found;
    }

    #[Override]
    public function value(string $key): ?string
    {
        $value = $this->db->scalar('SELECT data FROM legacy_string WHERE _key = ?', [$key]);
        return $value !== null ? (string) $value : null;
    }

    #[Override]
    public function describe(): string
    {
        return $this->label;
    }
}
