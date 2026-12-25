<?php

declare(strict_types=1);

namespace Inferno\Member;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Time\Duration;

/**
 * The most visitors online at once (members and guests; robots do not
 * count), and when that was. Raised whenever "who's online" is counted.
 */
final readonly class OnlineRecord
{
    private const string NAME = 'online.record';
    private const string CACHE_KEY = 'online.record';

    public function __construct(
        private Connection $db,
        private Cache $cache,
        private Clock $clock,
    ) {
    }

    /**
     * @return array{count: int, at: int}
     */
    public function get(): array
    {
        $value = $this->cache->remember(self::CACHE_KEY, Duration::fromHours(1), function (): string {
            $stored = $this->db->scalar('SELECT value FROM system_state WHERE name = ?', [self::NAME]);
            return is_string($stored) ? $stored : '';
        });
        return self::parse($value);
    }

    /**
     * Raises the record when more visitors than ever are online now.
     */
    public function observe(int $count): void
    {
        if ($count <= 0 || $count <= $this->get()['count']) {
            return;
        }
        $now = $this->clock->timestamp();
        $this->db->insertIgnore('system_state', ['name' => self::NAME, 'value' => self::format(0, 0), 'updated_at' => $now], ['name']);
        // The count is stored zero-padded in front, so comparing the text compares the counts on
        // every engine; two requests that both see a new record cannot lower it again.
        $raised = $this->db->execute(
            'UPDATE system_state SET value = ?, updated_at = ? WHERE name = ? AND value < ?',
            [self::format($count, $now), $now, self::NAME, sprintf('%010d', $count)],
        );
        if ($raised > 0) {
            $this->cache->delete(self::CACHE_KEY);
        }
    }

    private static function format(int $count, int $at): string
    {
        return sprintf('%010d:%d', $count, $at);
    }

    /**
     * @return array{count: int, at: int}
     */
    private static function parse(string $value): array
    {
        if (preg_match('/^(\d{10}):(\d+)$/', $value, $m) !== 1) {
            return ['count' => 0, 'at' => 0];
        }
        return ['count' => (int) $m[1], 'at' => (int) $m[2]];
    }
}
