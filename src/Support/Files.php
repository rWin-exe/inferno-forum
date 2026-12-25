<?php

declare(strict_types=1);

namespace Inferno\Support;

use FilesystemIterator;
use Generator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Walks directory trees.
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
}
