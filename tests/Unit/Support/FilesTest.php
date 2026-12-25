<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Support;

use Inferno\Support\Files;
use PHPUnit\Framework\TestCase;
use SplFileInfo;

final class FilesTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/inferno-files-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/a/b', 0o777, true);
        mkdir($this->directory . '/empty');
        file_put_contents($this->directory . '/top.txt', '1');
        file_put_contents($this->directory . '/a/middle.txt', '2');
        file_put_contents($this->directory . '/a/b/deep.txt', '3');
    }

    protected function tearDown(): void
    {
        foreach (Files::below($this->directory, directoriesToo: true) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testFilesBelowADirectory(): void
    {
        self::assertSame(['a/b/deep.txt', 'a/middle.txt', 'top.txt'], $this->relative(Files::below($this->directory)));
    }

    public function testDirectoriesComeAfterWhatTheyHold(): void
    {
        $all = $this->relative(Files::below($this->directory, directoriesToo: true));
        sort($all);
        self::assertSame(['a', 'a/b', 'a/b/deep.txt', 'a/middle.txt', 'empty', 'top.txt'], $all);

        $order = array_map(fn (SplFileInfo $f): string => substr($f->getPathname(), strlen($this->directory) + 1), iterator_to_array(Files::below($this->directory, directoriesToo: true), false));
        self::assertLessThan(array_search('a/b', $order, true), array_search('a/b/deep.txt', $order, true));
        self::assertLessThan(array_search('a', $order, true), array_search('a/b', $order, true));
    }

    public function testNothingBelowADirectoryThatDoesNotExist(): void
    {
        self::assertSame([], iterator_to_array(Files::below($this->directory . '/missing')));
    }

    /**
     * @param iterable<SplFileInfo> $files
     * @return list<string>
     */
    private function relative(iterable $files): array
    {
        $paths = [];
        foreach ($files as $file) {
            $paths[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($this->directory) + 1));
        }
        sort($paths);
        return $paths;
    }
}
