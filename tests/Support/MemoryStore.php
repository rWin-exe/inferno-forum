<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Storage\FileStore;
use Inferno\Storage\Keys;
use Inferno\Storage\StorageException;
use Override;

/**
 * A file store in memory that behaves like a bucket: no file has a path on
 * this server, so the board has to fetch everything through the store. It
 * can be switched off ($down) to act out a bucket that cannot be reached,
 * and it counts the reads, so a test can tell whether a request reached it.
 */
final class MemoryStore implements FileStore
{
    /** @var array<string, array{contents: string, type: string}> */
    public array $files = [];
    public bool $down = false;
    public int $reads = 0;

    #[Override]
    public function put(string $key, string $source, string $contentType): void
    {
        $contents = @file_get_contents($source);
        if ($contents === false) {
            throw new StorageException("The file {$source} could not be read.");
        }
        $this->putContents($key, $contents, $contentType);
    }

    #[Override]
    public function putContents(string $key, string $contents, string $contentType): void
    {
        $this->reachable();
        $this->files[Keys::check($key)] = ['contents' => $contents, 'type' => $contentType];
    }

    #[Override]
    public function get(string $key): ?string
    {
        $this->reachable();
        $this->reads++;
        return $this->files[Keys::check($key)]['contents'] ?? null;
    }

    #[Override]
    public function open(string $key, int $offset = 0, ?int $length = null): mixed
    {
        $contents = $this->get($key);
        if ($contents === null) {
            return null;
        }
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new StorageException('No memory stream.');
        }
        fwrite($stream, substr($contents, 0, $length === null ? null : $offset + $length));
        fseek($stream, $offset);
        return $stream;
    }

    #[Override]
    public function download(string $key, string $target): bool
    {
        $contents = $this->get($key);
        if ($contents === null) {
            return false;
        }
        if (file_put_contents($target, $contents) === false) {
            throw new StorageException("{$target} could not be written.");
        }
        return true;
    }

    #[Override]
    public function exists(string $key): bool
    {
        $this->reachable();
        return isset($this->files[Keys::check($key)]);
    }

    #[Override]
    public function delete(string $key): void
    {
        $this->reachable();
        unset($this->files[Keys::check($key)]);
    }

    #[Override]
    public function localPath(string $key): ?string
    {
        return null;
    }

    #[Override]
    public function describe(): string
    {
        return 'memory://test-bucket';
    }

    private function reachable(): void
    {
        if ($this->down) {
            throw new StorageException('The test bucket cannot be reached.');
        }
    }
}
