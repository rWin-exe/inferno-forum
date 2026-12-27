<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Cache;

use Inferno\Cache\CacheDirectory;
use Inferno\Kernel\Paths;
use Inferno\Support\Files;
use Inferno\Support\PhpFile;
use PHPUnit\Framework\TestCase;

/** What happens to storage/cache when the code's version changes. */
final class CacheDirectoryTest extends TestCase
{
    private string $base;
    private string $cache;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/inferno-cache-' . bin2hex(random_bytes(6));
        $this->cache = $this->base . '/storage/cache';
        PhpFile::write($this->cache . '/stamp.php', '0.0.9+old');
        PhpFile::write($this->cache . '/views/home.php', 'compiled');
    }

    protected function tearDown(): void
    {
        foreach (Files::below($this->base, directoriesToo: true) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->base);
    }

    public function testCachedDataGoesBeforeTheDirectoryCountsAsCurrent(): void
    {
        $directory = new CacheDirectory(new Paths($this->base));
        $seen = null;
        $clearData = function () use (&$seen): void {
            $seen = [is_file($this->cache . '/views/home.php'), is_file($this->cache . '/stamp.php')];
        };

        self::assertTrue($directory->refreshIfOutdated($clearData));
        self::assertSame([false, false], $seen, 'Whoever finds the stamp may use the cached data.');
        self::assertSame(CacheDirectory::stamp(), include $this->cache . '/stamp.php');

        $seen = null;
        self::assertFalse($directory->refreshIfOutdated($clearData));
        self::assertNull($seen);
    }

    /** It would delete what the first one, and everyone after it, has written since. */
    public function testARequestThatFindsAnotherOneClearingWaitsAndKeepsItsFiles(): void
    {
        $lock = fopen($this->cache . '/.lock', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        $code = 'require $argv[1]; $directory = new Inferno\Cache\CacheDirectory(new Inferno\Kernel\Paths($argv[2]));'
            . ' echo "ready\n"; echo $directory->refreshIfOutdated(static function (): void {}) ? "cleared" : "kept";';
        $request = proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 3) . '/src/autoload.php', $this->base], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($request);
        self::assertSame("ready\n", fgets($pipes[1]));
        usleep(200_000);
        self::assertFileExists($this->cache . '/views/home.php', 'It waits.');

        PhpFile::write($this->cache . '/stamp.php', CacheDirectory::stamp());
        flock($lock, LOCK_UN);
        fclose($lock);

        self::assertSame('kept', stream_get_contents($pipes[1]));
        proc_close($request);
        self::assertFileExists($this->cache . '/views/home.php');
    }
}
