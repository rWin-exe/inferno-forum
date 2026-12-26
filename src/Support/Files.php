<?php

declare(strict_types=1);

namespace Inferno\Support;

use FilesystemIterator;
use Generator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Walks directory trees and replaces files.
 */
final class Files
{
    /**
     * Everything below a directory: its files, and with $directoriesToo its
     * directories as well, each after what it holds, so that it can be
     * removed once it is empty. Nothing when the directory does not exist.
     *
     * @return Generator<int, SplFileInfo>
     */
    public static function below(string $directory, bool $directoriesToo = false): Generator
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            $directoriesToo ? RecursiveIteratorIterator::CHILD_FIRST : RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo) {
                yield $file;
            }
        }
    }

    /**
     * rename() for a file that others read or replace at the same time: they
     * find the old one or the new one, never none. Windows refuses while
     * another process has the file open or is replacing it: mostly for some
     * milliseconds, but for up to 0.4 seconds while a new PHP file is opened
     * for the first time. So it is asked again until the time is up.
     *
     * @param float $seconds how long to try on Windows; elsewhere the first attempt decides
     * @return bool false, with rename()'s warning, when the old file stays
     */
    public static function replace(string $from, string $to, float $seconds = 1.0): bool
    {
        $until = hrtime(true) + $seconds * 1e9;
        while (PHP_OS_FAMILY === 'Windows' && hrtime(true) < $until) {
            if (@rename($from, $to)) {
                return true;
            }
            usleep(10_000);
        }
        return rename($from, $to);
    }
}
