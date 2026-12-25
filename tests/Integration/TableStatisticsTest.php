<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Admin\Maintenance;

/**
 * What the query planner knows about the size of tables. Without it, databases
 * plan for a thousand rows in an empty table, or for none in a full one.
 */
final class TableStatisticsTest extends IntegrationTestCase
{
    // Statistics are gathered about what is committed.
    protected static bool $transactional = false;

    protected function tearDown(): void
    {
        static::$db->execute('DELETE FROM thread_prefixes');
        parent::tearDown();
    }

    public function testEveryTableIsLookedAtWhereTheEngineDoesNotDoSo(): void
    {
        $driver = static::$db->driver();
        if ($driver === 'mysql') {
            self::assertFalse(static::$db->refreshStatistics(), 'InnoDB does it by itself.');
            return;
        }
        // The migrations end with a look at the new tables.
        self::assertSame(0, $driver === 'pgsql' ? (int) $this->scalar("SELECT COUNT(*) FROM pg_class WHERE relkind = 'r' AND relnamespace = current_schema()::regnamespace AND reltuples < 0") : 0);

        $this->fill(7);
        self::assertTrue(static::$db->refreshStatistics());
        self::assertSame(7, $this->believed());
    }

    public function testFreshlyFilledTablesAreLookedAtOnEveryEngine(): void
    {
        $this->fill(9);
        self::assertTrue(static::$db->refreshStatistics(['thread_prefixes', 'users']));
        self::assertSame(9, $this->believed());

        // MariaDB and MySQL would end the transaction for it.
        static::$db->begin();
        self::assertSame(static::$db->driver() !== 'mysql', static::$db->refreshStatistics(['thread_prefixes']));
        self::assertTrue(static::$db->pdo()->inTransaction());
        static::$db->rollBack();
    }

    /** With thousands of threads in every forum, the newest are found through the index by time. */
    public function testTheNewestThreadsAreNotFoundBySortingAllOfThem(): void
    {
        if (static::$db->driver() !== 'sqlite') {
            self::markTestSkipped('Servers see by the LIMIT that few rows are wanted.');
        }
        static::$db->begin();
        try {
            foreach ([5, 6, 7] as $forum) {
                static::$db->insertMany('threads', array_map(static fn (int $i): array => [
                    'node_id' => $forum, 'user_id' => 1, 'username' => 'Admin', 'title' => "Thread {$i}", 'created_at' => $i, 'last_post_at' => $i * 7 % 3000, 'bumped_at' => $i * 7 % 3000,
                    'last_post_user_id' => 1, 'last_post_username' => 'Admin',
                ], range(1, 3000)));
            }
            $this->app()->container->get(Maintenance::class)->lookAtTables();
            foreach (['last_post_at', 'bumped_at'] as $time) {
                $plan = static::$db->select("EXPLAIN QUERY PLAN SELECT * FROM threads WHERE node_id IN (5, 6, 7) AND state = 'visible' ORDER BY {$time} DESC, id DESC LIMIT 25");
                self::assertSame("SCAN threads USING INDEX threads_{$time}_idx", $plan[0]['detail'] ?? '');
                self::assertStringNotContainsString('ORDER BY', implode(' ', array_column($plan, 'detail')));
            }
        } finally {
            static::$db->rollBack();
        }
    }

    private function fill(int $rows): void
    {
        static::$db->execute('DELETE FROM thread_prefixes');
        static::$db->insertMany('thread_prefixes', array_map(static fn (int $i): array => ['title' => "Prefix {$i}", 'style' => 'neutral', 'display_order' => $i, 'created_at' => $i], range(1, $rows)));
        if (static::$db->driver() === 'pgsql') {
            // Changes are counted a moment later otherwise.
            static::$db->scalar('SELECT pg_stat_force_next_flush()');
            static::$db->scalar('SELECT 1');
        }
    }

    /** How many rows the planner believes the table to have. */
    private function believed(): int
    {
        return (int) match (static::$db->driver()) {
            'pgsql' => $this->scalar("SELECT reltuples::bigint FROM pg_class WHERE oid = 'thread_prefixes'::regclass"),
            'mysql' => $this->scalar("SELECT table_rows FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'thread_prefixes'"),
            default => strtok((string) $this->scalar("SELECT stat FROM sqlite_stat1 WHERE tbl = 'thread_prefixes' LIMIT 1"), ' '),
        };
    }
}
