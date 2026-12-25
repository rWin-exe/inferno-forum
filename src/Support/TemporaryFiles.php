<?php

declare(strict_types=1);

namespace Inferno\Support;

use Error;
use RuntimeException;
use ZipArchive;

/**
 * Files that exist only while something is being made of them: the tables of
 * a backup, the parts of a member's export. They hold private data in plain
 * text, so whoever makes them removes them in a `finally`, also when the work
 * stops halfway.
 */
final class TemporaryFiles
{
    /** @var array<string, true> */
    private array $paths = [];

    /** A new, empty file that nobody but the board's own system user can read. */
    public function create(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        if ($path === false) {
            throw new RuntimeException('A temporary file could not be made in ' . sys_get_temp_dir() . '.');
        }
        $this->paths[$path] = true;
        return $path;
    }

    /** The same under a name of one's own, for a file that is renamed once it is complete. */
    public function begin(string $path): string
    {
        if (!@touch($path)) {
            throw new RuntimeException("{$path} cannot be written.");
        }
        // Some drives know no permissions; a backup may go there all the same.
        @chmod($path, 0o600);
        $this->paths[$path] = true;
        return $path;
    }

    /** Leaves a file to whoever asked for it. */
    public function keep(string $path): void
    {
        unset($this->paths[$path]);
    }

    /**
     * Removes them all.
     *
     * @param ZipArchive|null $archive the archive made of them; one that is still open is given up first,
     *                                 since PHP would otherwise write it when the object goes
     */
    public function remove(?ZipArchive $archive = null): void
    {
        try {
            $archive?->unchangeAll();
            @$archive?->close();
        } catch (Error) {
            // It is closed already.
        }
        foreach (array_keys($this->paths) as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->paths = [];
    }
}
