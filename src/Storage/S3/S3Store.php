<?php

declare(strict_types=1);

namespace Inferno\Storage\S3;

use Inferno\Storage\FileStore;
use Inferno\Storage\Keys;
use Inferno\Storage\StorageException;
use Override;

/**
 * Files in an S3-compatible bucket, under a prefix of their own
 * ("attachments/", "avatars/", …), so one bucket holds all of the board's
 * files and, with storage.s3.prefix, several boards can share a bucket.
 */
final readonly class S3Store implements FileStore
{
    public function __construct(
        private S3Client $client,
        private string $prefix,
    ) {
        if ($prefix !== '' && !Keys::valid(rtrim($prefix, '/'))) {
            throw new StorageException('The S3 prefix may only hold letters, digits, dots, dashes, underscores and slashes.');
        }
    }

    #[Override]
    public function put(string $key, string $source, string $contentType): void
    {
        $this->client->putFile($this->key($key), $source, $contentType);
    }

    #[Override]
    public function putContents(string $key, string $contents, string $contentType): void
    {
        $this->client->putContents($this->key($key), $contents, $contentType);
    }

    #[Override]
    public function get(string $key): ?string
    {
        $stream = $this->client->getStream($this->key($key));
        if ($stream === null) {
            return null;
        }
        $contents = stream_get_contents($stream);
        fclose($stream);
        return $contents === false ? null : $contents;
    }

    #[Override]
    public function open(string $key, int $offset = 0, ?int $length = null): mixed
    {
        if ($length === 0) {
            $empty = fopen('php://memory', 'w+b');
            return $empty === false ? null : $empty;
        }
        return $this->client->getStream($this->key($key), max(0, $offset), $length !== null ? max(0, $offset) + $length - 1 : null);
    }

    #[Override]
    public function download(string $key, string $target): bool
    {
        return $this->client->getToFile($this->key($key), $target);
    }

    #[Override]
    public function exists(string $key): bool
    {
        return $this->client->head($this->key($key)) !== null;
    }

    #[Override]
    public function delete(string $key): void
    {
        $this->client->delete($this->key($key));
    }

    #[Override]
    public function localPath(string $key): ?string
    {
        return null;
    }

    #[Override]
    public function describe(): string
    {
        return $this->client->address() . '/' . $this->prefix;
    }

    private function key(string $key): string
    {
        return $this->prefix . Keys::check($key);
    }
}
