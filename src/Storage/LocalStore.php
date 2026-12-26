<?php

declare(strict_types=1);

namespace Inferno\Storage;

use Inferno\Support\Files;
use Override;

/**
 * Files in a directory on this server. Writes go to a temporary file in
 * the same directory first and are then renamed into place, so a reader
 * never sees half a file.
 */
final readonly class LocalStore implements FileStore
{
    /**
     * @param int $directoryMode for directories made on the way
     * @param int $fileMode 0640 for files only the board reads, 0644 for those the web server sends itself
     */
    public function __construct(
        private string $root,
        private int $directoryMode = 0o750,
        private int $fileMode = 0o640,
    ) {
    }

    #[Override]
    public function put(string $key, string $source, string $contentType): void
    {
        $target = $this->path($key);
        $temporary = $this->temporary($target);
        if (!@copy($source, $temporary)) {
            throw new StorageException("The file could not be written to {$this->root}.");
        }
        $this->publish($temporary, $target);
    }

    #[Override]
    public function putContents(string $key, string $contents, string $contentType): void
    {
        $target = $this->path($key);
        $temporary = $this->temporary($target);
        if (@file_put_contents($temporary, $contents) !== strlen($contents)) {
            @unlink($temporary);
            throw new StorageException("The file could not be written to {$this->root}.");
        }
        $this->publish($temporary, $target);
    }

    #[Override]
    public function get(string $key): ?string
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return null;
        }
        $contents = @file_get_contents($path);
        return $contents === false ? null : $contents;
    }

    #[Override]
    public function open(string $key, int $offset = 0, ?int $length = null): mixed
    {
        $path = $this->path($key);
        $stream = is_file($path) ? @fopen($path, 'rb') : false;
        if ($stream === false) {
            return null;
        }
        if ($offset > 0) {
            fseek($stream, $offset);
        }
        return $stream;
    }

    #[Override]
    public function download(string $key, string $target): bool
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return false;
        }
        if (!@copy($path, $target)) {
            throw new StorageException("The file could not be copied to {$target}.");
        }
        return true;
    }

    #[Override]
    public function exists(string $key): bool
    {
        return is_file($this->path($key));
    }

    #[Override]
    public function delete(string $key): void
    {
        $path = $this->path($key);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    #[Override]
    public function localPath(string $key): string
    {
        return $this->path($key);
    }

    #[Override]
    public function describe(): string
    {
        return $this->root;
    }

    private function path(string $key): string
    {
        return rtrim($this->root, '/') . '/' . Keys::check($key);
    }

    private function temporary(string $target): string
    {
        $directory = dirname($target);
        if (!is_dir($directory) && !@mkdir($directory, $this->directoryMode, true) && !is_dir($directory)) {
            throw new StorageException("The directory {$directory} could not be created.");
        }
        return $target . '.' . bin2hex(random_bytes(6)) . '.tmp';
    }

    private function publish(string $temporary, string $target): void
    {
        @chmod($temporary, $this->fileMode);
        if (!@Files::replace($temporary, $target)) {
            @unlink($temporary);
            throw new StorageException("The file could not be written to {$this->root}.");
        }
    }
}
