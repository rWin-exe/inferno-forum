<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use FilesystemIterator;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Extensions directories for tests: a temporary directory of their own, the
 * example extension copied into it, extensions written on the spot, and the
 * clean-up, which deletes nothing it did not make.
 */
final class ExtensionFixtures
{
    private const string PREFIX = 'inferno-extensions-';

    /** @var list<string> the directories directory() made in this process (real paths) */
    private static array $made = [];

    /** A new, empty extensions directory. */
    public static function directory(): string
    {
        $directory = sys_get_temp_dir() . '/' . self::PREFIX . bin2hex(random_bytes(8));
        mkdir($directory, 0o700, true);
        self::$made[] = (string) realpath($directory);
        return $directory;
    }

    /**
     * Copies examples/extensions/<id> into $root, replacing an earlier copy.
     *
     * @return string the copy's directory
     */
    public static function copyExample(string $root, string $id = 'example/welcome-wall'): string
    {
        $source = dirname(__DIR__, 2) . '/examples/extensions/' . $id;
        $target = $root . '/' . $id;
        if (is_dir($target)) {
            self::remove($target);
        }
        self::copy($source, $target);
        return $target;
    }

    /**
     * Writes an extension: its extension.json (with its id) and its files.
     *
     * @param array<string, mixed> $manifest everything but the id
     * @param array<string, string> $files path inside the extension => contents
     * @return string its directory
     */
    public static function write(string $root, string $id, array $manifest, array $files = []): string
    {
        $directory = $root . '/' . $id;
        self::put($directory . '/extension.json', json_encode(['id' => $id, ...$manifest], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        foreach ($files as $path => $contents) {
            self::put($directory . '/' . $path, $contents);
        }
        return $directory;
    }

    /** Writes a file, with the directories it needs. */
    public static function put(string $file, string $contents): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }
        file_put_contents($file, $contents);
    }

    /**
     * Deletes a directory made by directory() in this process, or one inside
     * it, with everything in it. Symbolic links are removed, never followed.
     * Anything else is refused: a mistake in a test must not delete other
     * files.
     */
    public static function remove(string $directory): void
    {
        if (!file_exists($directory) && !is_link($directory)) {
            return;
        }
        if (!self::isRemovable($directory)) {
            throw new LogicException("Refusing to delete {$directory}: ExtensionFixtures did not make it.");
        }
        $real = (string) realpath($directory);
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir() && !$item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($real);
    }

    /** Whether remove() would delete it: a real directory (not a link to one) that directory() made, or one inside it. */
    public static function isRemovable(string $directory): bool
    {
        if ($directory === '' || is_link($directory) || !is_dir($directory)) {
            return false;
        }
        $real = realpath($directory);
        return $real !== false && array_any(self::$made, static fn (string $made): bool => $made !== '' && ($real === $made || str_starts_with($real, $made . '/')));
    }

    private static function copy(string $source, string $target): void
    {
        mkdir($target, 0o777, true);
        foreach (new FilesystemIterator($source, FilesystemIterator::SKIP_DOTS) as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isLink()) {
                continue;
            }
            $destination = $target . '/' . $item->getFilename();
            if ($item->isDir()) {
                self::copy($item->getPathname(), $destination);
            } else {
                copy($item->getPathname(), $destination);
            }
        }
    }
}
