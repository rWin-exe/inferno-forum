<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Storage;

use Inferno\Storage\Keys;
use Inferno\Storage\LocalStore;
use Inferno\Tests\Support\FileReader;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalStoreTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/inferno-store-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        // Only ever this test's own directory under the system's temporary directory.
        if ($this->root !== '' && str_starts_with($this->root, sys_get_temp_dir() . '/inferno-store-') && is_dir($this->root)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->root);
        }
    }

    /** Such as an avatar that somebody's browser is loading. */
    public function testAFileThatIsBeingReadIsReplaced(): void
    {
        $store = new LocalStore($this->root);
        $store->putContents('avatar.webp', 'old', 'image/webp');
        $reader = FileReader::open($this->root . '/avatar.webp', 60);

        $store->putContents('avatar.webp', 'new', 'image/webp');

        self::assertSame('new', $store->get('avatar.webp'));
        proc_close($reader);
    }

    public function testStoresReadsAndRemovesFiles(): void
    {
        $store = new LocalStore($this->root . '/files', 0o750, 0o640);
        $source = $this->root . '/source.bin';
        file_put_contents($source, 'abcdefghij');

        $store->put('2026/12/a.bin', $source, 'application/octet-stream');
        $store->putContents('b.txt', 'hello', 'text/plain');

        self::assertFileExists($source, 'The source is left alone.');
        self::assertSame('abcdefghij', $store->get('2026/12/a.bin'));
        self::assertSame('hello', $store->get('b.txt'));
        self::assertTrue($store->exists('b.txt'));
        self::assertSame($this->root . '/files/b.txt', $store->localPath('b.txt'));
        self::assertSame(0o640, fileperms($this->root . '/files/b.txt') & 0o777);
        self::assertSame(0o750, fileperms($this->root . '/files/2026') & 0o777);

        $stream = $store->open('2026/12/a.bin', 3);
        self::assertIsResource($stream);
        self::assertSame('defg', fread($stream, 4));
        fclose($stream);

        $copy = $this->root . '/copy.bin';
        self::assertTrue($store->download('2026/12/a.bin', $copy));
        self::assertSame('abcdefghij', file_get_contents($copy));

        $store->delete('b.txt');
        $store->delete('b.txt');
        self::assertFalse($store->exists('b.txt'));
        self::assertNull($store->get('b.txt'));
        self::assertNull($store->open('b.txt'));
        self::assertFalse($store->download('b.txt', $this->root . '/none'));
        self::assertFileDoesNotExist($this->root . '/none');
        self::assertSame([], glob($this->root . '/files/*.tmp') ?: [], 'No temporary files stay behind.');
    }

    public function testReplacesAFileWhole(): void
    {
        $store = new LocalStore($this->root);
        $store->putContents('x.css', str_repeat('a', 1000), 'text/css');
        $store->putContents('x.css', 'b', 'text/css');

        self::assertSame('b', $store->get('x.css'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'parent' => ['../config/local.php'];
        yield 'parent inside' => ['a/../../b'];
        yield 'dot part' => ['a/./b'];
        yield 'absolute' => ['/etc/passwd'];
        yield 'double slash' => ['a//b'];
        yield 'trailing slash' => ['a/'];
        yield 'backslash' => ['a\\b'];
        yield 'NUL byte' => ["a\0b"];
        yield 'space' => ['a b.jpg'];
        yield 'too long' => [str_repeat('a', Keys::MAX_LENGTH + 1)];
    }

    #[DataProvider('badKeys')]
    public function testRefusesNamesTheBoardWouldNotMake(string $key): void
    {
        $store = new LocalStore($this->root);
        self::assertFalse(Keys::valid($key));
        $this->expectException(InvalidArgumentException::class);
        $store->putContents($key, 'x', 'text/plain');
    }
}
