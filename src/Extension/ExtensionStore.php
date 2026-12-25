<?php

declare(strict_types=1);

namespace Inferno\Extension;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;

/**
 * Which extensions are installed, in which version (the one whose migrations
 * ran) and whether they are turned on. Every request asks which are on, so
 * that answer is cached.
 */
final readonly class ExtensionStore
{
    private const string CACHE_KEY = 'extensions.enabled';

    public function __construct(
        private Connection $db,
        private Cache $cache,
        private Clock $clock,
    ) {
    }

    /**
     * @return array<string, string> id => installed version, of the extensions turned on
     */
    public function enabled(): array
    {
        return $this->cache->remember(self::CACHE_KEY, null, function (): array {
            $enabled = [];
            foreach ($this->db->select('SELECT id, version FROM extensions WHERE is_enabled = ? ORDER BY id', [true]) as $row) {
                $enabled[(string) $row['id']] = (string) $row['version'];
            }
            return $enabled;
        });
    }

    /**
     * @return array<string, array{version: string, enabled: bool, installed_at: int, updated_at: int}>
     */
    public function all(): array
    {
        $all = [];
        foreach ($this->db->select('SELECT * FROM extensions ORDER BY id') as $row) {
            $all[(string) $row['id']] = [
                'version' => (string) $row['version'],
                'enabled' => (bool) $row['is_enabled'],
                'installed_at' => (int) $row['installed_at'],
                'updated_at' => (int) $row['updated_at'],
            ];
        }
        return $all;
    }

    public function add(string $id, string $version, bool $enabled): void
    {
        $now = $this->clock->timestamp();
        $this->db->insert('extensions', ['id' => $id, 'version' => $version, 'is_enabled' => $enabled, 'installed_at' => $now, 'updated_at' => $now], idColumn: null);
        $this->forget();
    }

    public function setVersion(string $id, string $version): void
    {
        $this->db->update('extensions', ['version' => $version, 'updated_at' => $this->clock->timestamp()], ['id' => $id]);
        $this->forget();
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $this->db->update('extensions', ['is_enabled' => $enabled, 'updated_at' => $this->clock->timestamp()], ['id' => $id]);
        $this->forget();
    }

    public function remove(string $id): void
    {
        $this->db->delete('extensions', ['id' => $id]);
        $this->forget();
    }

    public function forget(): void
    {
        $this->cache->delete(self::CACHE_KEY);
    }
}
