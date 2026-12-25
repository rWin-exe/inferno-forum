<?php

declare(strict_types=1);

namespace Inferno\Storage;

use Inferno\Kernel\Config;
use Inferno\Kernel\Paths;
use Inferno\Storage\S3\S3Client;
use Inferno\Storage\S3\S3Store;
use Inferno\Support\Value;

/**
 * The board's file stores: attachments (with their thumbnails), avatars,
 * and the appearance files (logos, the site icon, the board's stylesheets).
 *
 * With storage.driver "local", the default, they are directories on this
 * server: storage/attachments, public/data/avatars and public/data/appearance.
 * With "s3" they are prefixes in one S3-compatible bucket that every web
 * server shares, so a board can run on several servers without a shared
 * file system.
 */
final readonly class Stores
{
    /**
     * @param bool $remote whether the files live elsewhere than this server's disk
     * @param FileStore|null $appearanceCopies with remote stores: public/data/appearance, where each server keeps copies of the appearance files for the web server to send
     */
    public function __construct(
        public FileStore $attachments,
        public FileStore $avatars,
        public FileStore $appearance,
        public bool $remote = false,
        public ?FileStore $appearanceCopies = null,
        public ?S3Client $s3 = null,
        /** What is wrong with the settings, when they are wrong. */
        public string $problem = '',
    ) {
    }

    /**
     * The stores config/storage.php asks for. Wrong settings do not stop the
     * board: its pages keep working, and every file operation reports the
     * problem (as does the system status page) until it is fixed.
     */
    public static function fromConfig(Config $config, Paths $paths): self
    {
        $driver = Value::string($config->get('storage.driver', 'local'));
        try {
            return match ($driver) {
                'local' => self::local($paths),
                's3' => self::s3($config->map('storage.s3'), $paths),
                default => throw new StorageException('storage.driver must be "local" or "s3".'),
            };
        } catch (StorageException $e) {
            $unavailable = new UnavailableStore($e->getMessage());
            return new self($unavailable, $unavailable, $unavailable, remote: true, appearanceCopies: self::copies($paths), problem: $e->getMessage());
        }
    }

    public static function local(Paths $paths): self
    {
        return new self(
            new LocalStore($paths->storage('attachments'), 0o750, 0o640),
            // The web server sends these itself.
            new LocalStore($paths->public('data/avatars'), 0o755, 0o644),
            new LocalStore($paths->public('data/appearance'), 0o755, 0o644),
        );
    }

    /**
     * @param array<string, mixed> $settings the "s3" part of config/storage.php
     * @throws StorageException when a setting is missing or malformed
     */
    public static function s3(array $settings, Paths $paths): self
    {
        $client = S3Client::fromConfig($settings);
        $prefix = trim(is_string($settings['prefix'] ?? null) ? $settings['prefix'] : '', '/');
        $prefix = $prefix === '' ? '' : $prefix . '/';
        return new self(
            new S3Store($client, $prefix . 'attachments/'),
            new S3Store($client, $prefix . 'avatars/'),
            new S3Store($client, $prefix . 'appearance/'),
            remote: true,
            appearanceCopies: self::copies($paths),
            s3: $client,
        );
    }

    private static function copies(Paths $paths): FileStore
    {
        return new LocalStore($paths->public('data/appearance'), 0o755, 0o644);
    }

    /** One of the stores by its name (FileRemover::STORES). */
    public function named(string $store): FileStore
    {
        return match ($store) {
            'attachments' => $this->attachments,
            'avatars' => $this->avatars,
            'appearance' => $this->appearance,
            default => throw new \InvalidArgumentException("No file store \"{$store}\"."),
        };
    }

    /** "local" or "s3", for messages and the system status. */
    public function driver(): string
    {
        return $this->remote ? 's3' : 'local';
    }
}
