<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Kernel;

use Inferno\Kernel\Application;
use PHPUnit\Framework\TestCase;

final class SchemaVersionTest extends TestCase
{
    /**
     * Boards compare Application::SCHEMA with their database to notice that an
     * update is pending, so it must name the newest migration.
     */
    public function testTheCodeNamesItsNewestMigration(): void
    {
        $migrations = array_map(static fn (string $file): string => basename($file, '.php'), glob(dirname(__DIR__, 3) . '/database/migrations/*.php') ?: []);
        sort($migrations, SORT_STRING);
        self::assertSame(end($migrations), Application::SCHEMA, 'Set Application::SCHEMA to the name of the migration you added.');
    }
}
