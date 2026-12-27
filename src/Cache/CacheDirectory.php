<?php

declare(strict_types=1);

namespace Inferno\Cache;

use Closure;
use Error;
use Inferno\Kernel\Application;
use Inferno\Kernel\Paths;
use Inferno\Support\Files;
use Inferno\Support\PhpFile;

/**
 * storage/cache: compiled templates, routes and phrases, and cached data.
 * In production the compiled files are not checked against their sources,
 * so they are thrown away whenever the code's version changes: deploying a
 * new release needs no extra step to clear them.
 */
final readonly class CacheDirectory
{
    private const string STAMP = 'stamp.php';
    /** Held while the directory is cleared; like .gitkeep, it stays. */
    private const string LOCK = '.lock';

    public function __construct(private Paths $paths)
    {
    }

    /** The version the cached files belong to. */
    public static function stamp(): string
    {
        return Application::VERSION . '+' . Application::SCHEMA;
    }

    /**
     * Clears the directory once when it was filled by another version of the
     * code. Of the requests that find it so at the same time, one clears it
     * and the others wait: they would delete what it writes next.
     *
     * @param Closure(): void $clearData clears cached data, which may be somewhere else (Redis)
     * @return bool whether it was cleared
     */
    public function refreshIfOutdated(Closure $clearData): bool
    {
        if ($this->filledBy() === self::stamp()) {
            return false;
        }
        if (!is_dir($this->paths->cache()) || !is_writable($this->paths->cache())) {
            return false;
        }
        return $this->alone(function () use ($clearData): bool {
            // Another request may have done it meanwhile, which OPcache does not notice at once.
            PhpFile::forgetCompiled($this->paths->cache(self::STAMP));
            if ($this->filledBy() === self::stamp()) {
                return false;
            }
            $this->deleteAll();
            $clearData();
            $this->mark();
            return true;
        });
    }

    /** The version that filled the directory, or null when that is not known. */
    private function filledBy(): mixed
    {
        $file = $this->paths->cache(self::STAMP);
        try {
            return is_file($file) ? PhpFile::load($file) : null;
        } catch (Error) {
            return null;
        }
    }

    /**
     * Deletes everything in the directory and marks it as belonging to this
     * version of the code.
     *
     * @return int the number of files and directories deleted
     */
    public function clear(): int
    {
        return $this->alone(function (): int {
            $count = $this->deleteAll();
            $this->mark();
            return $count;
        });
    }

    /**
     * Runs $work while no other process clears the directory.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    private function alone(Closure $work): mixed
    {
        // Read-only is enough for a lock; without any handle, processes are not kept apart.
        $path = $this->paths->cache(self::LOCK);
        $lock = @fopen($path, 'c') ?: @fopen($path, 'r');
        if ($lock === false) {
            return $work();
        }
        try {
            flock($lock, LOCK_EX);
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return int the number of files and directories deleted */
    private function deleteAll(): int
    {
        $directory = $this->paths->cache();
        $count = 0;
        if (is_dir($directory)) {
            foreach (Files::below($directory, directoriesToo: true) as $file) {
                if (in_array($file->getFilename(), ['.gitkeep', self::LOCK], true)) {
                    continue;
                }
                if ($file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname())) {
                    $count++;
                }
            }
        }
        return $count;
    }

    /** Without the stamp, the next request clears the directory once more. */
    private function mark(): void
    {
        PhpFile::cache($this->paths->cache(self::STAMP), self::stamp());
    }
}
