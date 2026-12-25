<?php

declare(strict_types=1);

namespace Inferno\Storage;

/**
 * Where the board keeps files it was given: attachments and their
 * thumbnails, avatars, logos, the site icon and the board's stylesheets.
 *
 * A store is either a directory on this server (LocalStore) or a bucket in
 * S3-compatible object storage that every web server shares (S3Store).
 * Keys are relative names such as "2026/12/9f3c….jpg": letters, digits,
 * dots, dashes, underscores and slashes (see Keys::check()).
 */
interface FileStore
{
    /**
     * Stores a copy of the local file $source under $key, replacing what
     * was there. The source is left as it is.
     *
     * @throws StorageException when the file cannot be stored
     */
    public function put(string $key, string $source, string $contentType): void;

    /**
     * @throws StorageException when the contents cannot be stored
     */
    public function putContents(string $key, string $contents, string $contentType): void;

    /**
     * The whole file, or null when there is none. Meant for small files.
     *
     * @throws StorageException when the store cannot be reached
     */
    public function get(string $key): ?string;

    /**
     * Opens the file for reading, from byte $offset on, $length bytes of it
     * (or to its end). The stream is positioned at $offset.
     *
     * @return resource|null null when there is no such file
     * @throws StorageException when the store cannot be reached
     */
    public function open(string $key, int $offset = 0, ?int $length = null): mixed;

    /**
     * Copies the file to the local path $target.
     *
     * @return bool false when there is no such file
     * @throws StorageException when the store cannot be reached or $target cannot be written
     */
    public function download(string $key, string $target): bool;

    /**
     * @throws StorageException when the store cannot be reached
     */
    public function exists(string $key): bool;

    /**
     * Removes the file. Removing a file that is not there is not an error.
     *
     * @throws StorageException when the store cannot be reached
     */
    public function delete(string $key): void;

    /** The file's path on this server, for stores that are a local directory; null otherwise. */
    public function localPath(string $key): ?string;

    /** Where the files are kept, for messages: a directory, or a bucket's address (never credentials). */
    public function describe(): string;
}
