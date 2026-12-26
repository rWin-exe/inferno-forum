<?php

declare(strict_types=1);

namespace Inferno\Cache;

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

    public function __construct(private Paths $paths)
    {
    }

    /** The version the cached files belong to. */
    public static function stamp(): string
    {
        return Application::VERSION . '+' . Application::SCHEMA;
    }

    /**
     * Clears the directory once when it was filled by another version of the code.
     *
     * @return bool whether it was cleared
     */
    public function refreshIfOutdated(): bool
    {
        if ($this->filledBy() === self::stamp()) {
            return false;
        }
        if (!is_dir($this->paths->cache()) || !is_writable($this->paths->cache())) {
            return false;
        }
        $this->clear();
        return true;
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
        $directory = $this->paths->cache();
        $count = 0;
        if (is_dir($directory)) {
            foreach (Files::below($directory, directoriesToo: true) as $file) {
                if ($file->getFilename() === '.gitkeep') {
                    continue;
                }
                if ($file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname())) {
                    $count++;
                }
            }
        }
        // Without the stamp, the next request clears the directory once more.
        PhpFile::cache($this->paths->cache(self::STAMP), self::stamp());
        return $count;
    }
}
