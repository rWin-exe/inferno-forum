<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Database\Connection;

/**
 * The database the integration tests run against, chosen with
 * INFERNO_TEST_DB (sqlite | pgsql | mysql).
 */
final class TestDatabase
{
    public static function engine(): string
    {
        $engine = getenv('INFERNO_TEST_DB') ?: 'sqlite';
        return in_array($engine, ['pgsql', 'mysql'], true) ? $engine : 'sqlite';
    }

    /**
     * Connection settings for the server databases (MariaDB, PostgreSQL).
     *
     * @return array{host: string, port: int, database: string, username: string, password: string}
     */
    public static function credentials(): array
    {
        return [
            'host' => getenv('INFERNO_TEST_DB_HOST') ?: '127.0.0.1',
            'port' => (int) getenv('INFERNO_TEST_DB_PORT') ?: (self::engine() === 'pgsql' ? 5432 : 3306),
            'database' => getenv('INFERNO_TEST_DB_NAME') ?: 'inferno_test',
            'username' => getenv('INFERNO_TEST_DB_USER') ?: 'inferno',
            'password' => getenv('INFERNO_TEST_DB_PASSWORD') ?: 'inferno-dev-pw',
        ];
    }

    public static function connect(): Connection
    {
        return match (self::engine()) {
            'pgsql' => Connection::fromConfig(['driver' => 'pgsql', ...self::credentials()], logging: true),
            'mysql' => Connection::fromConfig(['driver' => 'mysql', ...self::credentials()], logging: true),
            default => Connection::fromConfig(['driver' => 'sqlite', 'database' => ':memory:'], logging: true),
        };
    }

    /** Leaves a server database empty, as a fresh installation finds it. */
    public static function dropAllTables(Connection $db): void
    {
        match ($db->driver()) {
            'pgsql' => (static function () use ($db): void {
                $db->execute('DROP SCHEMA public CASCADE');
                $db->execute('CREATE SCHEMA public');
            })(),
            'mysql' => array_map(static fn (string $t) => $db->execute("DROP TABLE `{$t}`"), $db->column('SHOW TABLES')),
            default => null,
        };
    }
}
