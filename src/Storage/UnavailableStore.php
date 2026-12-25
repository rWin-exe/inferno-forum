<?php

declare(strict_types=1);

namespace Inferno\Storage;

use Override;

/**
 * Stands in for a store whose settings are wrong (storage.driver "s3"
 * without a bucket, say). Pages keep working; every file operation fails
 * with the reason, which the system status page shows as well.
 */
final readonly class UnavailableStore implements FileStore
{
    public function __construct(private string $reason)
    {
    }

    #[Override]
    public function put(string $key, string $source, string $contentType): void
    {
        throw $this->failure();
    }

    #[Override]
    public function putContents(string $key, string $contents, string $contentType): void
    {
        throw $this->failure();
    }

    #[Override]
    public function get(string $key): ?string
    {
        throw $this->failure();
    }

    #[Override]
    public function open(string $key, int $offset = 0, ?int $length = null): mixed
    {
        throw $this->failure();
    }

    #[Override]
    public function download(string $key, string $target): bool
    {
        throw $this->failure();
    }

    #[Override]
    public function exists(string $key): bool
    {
        throw $this->failure();
    }

    #[Override]
    public function delete(string $key): void
    {
        throw $this->failure();
    }

    #[Override]
    public function localPath(string $key): ?string
    {
        return null;
    }

    #[Override]
    public function describe(): string
    {
        return 'unavailable: ' . $this->reason;
    }

    private function failure(): StorageException
    {
        return new StorageException('File storage is not set up correctly: ' . $this->reason);
    }
}
