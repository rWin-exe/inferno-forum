<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Database;

use Inferno\Database\Connection;
use Inferno\Database\DatabaseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Database settings come from configuration files, environment variables and
 * the installer's form, so their types are checked before PDO sees them.
 */
final class ConnectionSettingsTest extends TestCase
{
    public function testConnectsWithValidSettings(): void
    {
        $connection = Connection::fromConfig(['driver' => 'sqlite', 'database' => ':memory:', 'persistent' => '1']);
        self::assertSame('sqlite', $connection->driver());
        self::assertSame(1, (int) $connection->scalar('SELECT 1'));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidSettings(): iterable
    {
        yield 'no driver' => [['database' => ':memory:'], 'name no driver'];
        yield 'empty driver' => [['driver' => ''], 'name no driver'];
        yield 'driver as a list' => [['driver' => ['sqlite']], 'name no driver'];
        yield 'unknown driver' => [['driver' => 'oracle'], "Unsupported database driver 'oracle'"];
        yield 'database as a list' => [['driver' => 'sqlite', 'database' => ['a']], "'database' must be text"];
        yield 'password as a float' => [['driver' => 'mysql', 'password' => 1.5], "'password' must be text"];
        yield 'port with letters' => [['driver' => 'pgsql', 'host' => 'db', 'port' => '54x2'], 'port must be a number from 1 to 65535'];
        yield 'port zero' => [['driver' => 'pgsql', 'host' => 'db', 'port' => 0], 'port must be a number from 1 to 65535'];
        yield 'port too high' => [['driver' => 'mysql', 'port' => 70000], 'port must be a number from 1 to 65535'];
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('invalidSettings')]
    public function testRefusesSettingsOfTheWrongType(array $settings, string $message): void
    {
        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage($message);
        Connection::fromConfig($settings);
    }
}
