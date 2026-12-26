<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Kernel;

use Inferno\Database\Connection;
use Inferno\Kernel\Application;
use Inferno\Kernel\Paths;
use PHPUnit\Framework\TestCase;

/**
 * A relative SQLite path means the same file whichever directory PHP was
 * started in (PHP-FPM starts in "/", cron and the console elsewhere).
 */
final class DatabasePathTest extends TestCase
{
    public function testRelativeSqlitePathsAreTakenFromTheInstallation(): void
    {
        $base = dirname(__DIR__, 3);
        $relative = 'storage/cache/database-path-test-' . bin2hex(random_bytes(4)) . '.sqlite';
        $previous = (string) getcwd();
        chdir(sys_get_temp_dir());
        try {
            $app = new Application($base, [
                'app' => ['env' => 'testing', 'key' => base64_encode(str_repeat('k', 32))],
                'database' => ['driver' => 'sqlite', 'database' => $relative],
            ]);
            self::assertSame(1, (int) $app->container->get(Connection::class)->scalar('SELECT 1'));
            self::assertFileExists($base . '/' . $relative);
            self::assertFileDoesNotExist(sys_get_temp_dir() . '/' . $relative);
        } finally {
            chdir($previous);
            @unlink($base . '/' . $relative);
        }
    }

    public function testPathsFromTheConfigurationBelongToTheInstallation(): void
    {
        $paths = new Paths('/srv/inferno/');
        self::assertSame('/srv/inferno/storage/board.sqlite', $paths->absolute('storage/board.sqlite'));
        foreach (['/var/db/board.sqlite', ':memory:', 'file:board.sqlite?mode=ro', 'C:\\data\\board.sqlite', 'D:/board.sqlite', ''] as $kept) {
            self::assertSame($kept, $paths->absolute($kept));
        }
    }

    public function testDirectoriesAreFoundWithinOthersWithEitherSeparator(): void
    {
        foreach (['/srv/board/public', '/srv/board/public/', '/srv/board/public/data', '/srv/board/public/data/avatars'] as $directory) {
            self::assertTrue(Paths::within($directory, '/srv/board/public'), $directory);
            // As realpath() gives them on Windows.
            self::assertTrue(Paths::within('C:' . strtr($directory, '/', '\\'), 'C:\\srv\\board\\public'), $directory);
        }
        foreach (['/srv/board', '/srv/board/storage', '/srv/board/public-old', '/public/data'] as $directory) {
            self::assertFalse(Paths::within($directory, '/srv/board/public'), $directory);
            self::assertFalse(Paths::within('C:' . strtr($directory, '/', '\\'), 'C:\\srv\\board\\public'), $directory);
        }
        self::assertTrue(Paths::within('/srv', '/'));
        self::assertTrue(Paths::within('C:\\srv', 'C:\\'));
        self::assertFalse(Paths::within('D:\\srv\\board\\public\\data', 'C:\\srv\\board\\public'));
    }
}
