<?php

declare(strict_types=1);

namespace Inferno\Storage;

use Generator;
use Inferno\Appearance\AppearanceService;
use Inferno\Appearance\LookFiles;
use Inferno\Attachment\AttachmentService;
use Inferno\Database\Connection;
use Inferno\User\AvatarService;

/**
 * Copies the files the board knows of from one set of stores to another:
 * from this server's disk into a bucket before a board switches to it
 * (bin/inferno storage:copy), or back when it leaves the bucket.
 *
 * Only what the target lacks is copied, so a copy that stopped half-way
 * just runs again, and a second run after the switch picks up what was
 * uploaded in between. Nothing is ever removed from either side.
 */
final readonly class StorageCopier
{
    private const int BATCH = 500;

    public function __construct(
        private Connection $db,
        private AppearanceService $appearance,
    ) {
    }

    /**
     * Every file the board knows of: attachments with their thumbnails,
     * avatars in both sizes and the files of the board's look.
     *
     * @return Generator<int, array{store: string, key: string, type: string}>
     */
    public function files(): Generator
    {
        $after = 0;
        do {
            $rows = $this->db->select('SELECT id, storage_key, mime, has_thumbnail FROM attachments WHERE id > ? ORDER BY id LIMIT ' . self::BATCH, [$after]);
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                foreach (AttachmentService::keys((string) $row['storage_key'], (bool) $row['has_thumbnail']) as $key) {
                    yield ['store' => 'attachments', 'key' => $key, 'type' => str_ends_with($key, '.thumb.webp') ? 'image/webp' : (string) $row['mime']];
                }
            }
        } while (count($rows) === self::BATCH);

        $after = 0;
        do {
            $ids = array_map(intval(...), $this->db->column('SELECT id FROM users WHERE avatar_version > 0 AND id > ? ORDER BY id LIMIT ' . self::BATCH, [$after]));
            foreach ($ids as $after) {
                foreach (array_keys(AvatarService::SIZES) as $size) {
                    yield ['store' => 'avatars', 'key' => AvatarService::key($after, $size), 'type' => 'image/webp'];
                }
            }
        } while (count($ids) === self::BATCH);

        foreach ($this->appearance->currentFiles() as $name) {
            yield ['store' => 'appearance', 'key' => $name, 'type' => LookFiles::type($name)];
        }
    }

    /**
     * Copies each file $to lacks from $from.
     *
     * @param (callable(string $store, string $key, string $outcome, string $error): void)|null $progress
     *        called for every file; $outcome is copied, present (already there), missing (not in $from either) or failed
     * @return array{copied: int, present: int, missing: int, failed: int}
     */
    public function copy(Stores $from, Stores $to, bool $dryRun = false, ?callable $progress = null): array
    {
        $counts = ['copied' => 0, 'present' => 0, 'missing' => 0, 'failed' => 0];
        foreach ($this->files() as ['store' => $store, 'key' => $key, 'type' => $type]) {
            $source = $from->named($store);
            $target = $to->named($store);
            $error = '';
            try {
                $outcome = match (true) {
                    $target->exists($key) => 'present',
                    !$source->exists($key) => 'missing',
                    default => 'copied',
                };
                if ($outcome === 'copied' && !$dryRun) {
                    self::transfer($source, $target, $key, $type);
                }
            } catch (StorageException $e) {
                $outcome = 'failed';
                $error = $e->getMessage();
            }
            $counts[$outcome]++;
            if ($progress !== null) {
                $progress($store, $key, $outcome, $error);
            }
        }
        return $counts;
    }

    /** @throws StorageException */
    private static function transfer(FileStore $source, FileStore $target, string $key, string $type): void
    {
        $path = $source->localPath($key);
        if ($path !== null) {
            $target->put($key, $path, $type);
            return;
        }
        $temporary = tempnam(sys_get_temp_dir(), 'inferno-copy-');
        if ($temporary === false) {
            throw new StorageException('No temporary file could be made.');
        }
        try {
            if (!$source->download($key, $temporary)) {
                throw new StorageException("{$key} went away while it was copied.");
            }
            $target->put($key, $temporary, $type);
        } finally {
            @unlink($temporary);
        }
    }
}
