<?php

declare(strict_types=1);

namespace Inferno\Backup;

/**
 * Keeps files of the board for a while by giving them a second name (a hard
 * link), so that they stay readable as they are even if the board deletes or
 * replaces them meanwhile, without the room a copy takes.
 *
 * The board never writes into a file that is there; it puts a new one in its
 * place. A second name takes the same file system, so the names are made in
 * the storage directory; where that does not work, the caller copies.
 */
final class FileLinks
{
    /** Leftovers of a backup that was killed are removed after this many seconds. */
    private const int STALE = 86_400;

    private ?string $directory = null;
    private int $count = 0;
    private bool $works = true;

    /**
     * @param string $parent where to make the names, in a directory of their own for each backup
     */
    public function __construct(private readonly string $parent)
    {
    }

    /** The file's second name, or null where it cannot have one. */
    public function hold(string $path): ?string
    {
        if (!$this->works || !is_file($path)) {
            return null;
        }
        $this->directory ??= $this->makeDirectory();
        $name = $this->directory === null ? null : $this->directory . '/' . $this->count++;
        if ($name === null || !function_exists('link') || !@link($path, $name)) {
            // Another file system, or one without links: no use in trying with every file.
            // One that was deleted this very moment says nothing about the others.
            clearstatcache(true, $path);
            $this->works = !file_exists($path);
            return null;
        }
        return $name;
    }

    /** Takes the second names away; the files themselves stay. */
    public function release(): void
    {
        if ($this->directory !== null) {
            self::remove($this->directory);
            $this->directory = null;
            // Unless another backup is under way.
            @rmdir($this->parent);
        }
    }

    private function makeDirectory(): ?string
    {
        $this->clearLeftovers();
        $directory = $this->parent . '/' . bin2hex(random_bytes(8));
        return @mkdir($directory, 0o700, true) ? $directory : null;
    }

    private function clearLeftovers(): void
    {
        foreach (glob($this->parent . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (preg_match('~/[0-9a-f]{16}$~', $directory) === 1 && !is_link($directory) && (int) @filemtime($directory) < time() - self::STALE) {
                self::remove($directory);
            }
        }
    }

    /** Only what hold() makes: numbered names directly in the directory. */
    private static function remove(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $name) {
            if (ctype_digit($name)) {
                @unlink($directory . '/' . $name);
            }
        }
        @rmdir($directory);
    }
}
