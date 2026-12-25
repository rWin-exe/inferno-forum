<?php

declare(strict_types=1);

namespace Inferno\Storage;

use Inferno\Database\Connection;
use Inferno\Database\UniqueConstraintViolation;
use Inferno\Kernel\Clock;
use Inferno\Support\Logger;

/**
 * Removes stored files, and makes sure they go even when the store cannot
 * be reached at that moment: a file that could not be removed is noted in
 * file_deletions, and cron tries again until it is gone. Content a member
 * deleted (or an erased account's files) does not stay in a bucket because
 * the bucket was briefly unreachable.
 */
final readonly class FileRemover
{
    public const array STORES = ['attachments', 'avatars', 'appearance'];
    private const int BATCH = 500;

    public function __construct(
        private Stores $stores,
        private Connection $db,
        private Clock $clock,
        private Logger $logger,
    ) {
    }

    /** Removes files from one of the stores, now or (if it cannot be reached) later. */
    public function remove(string $store, string ...$keys): void
    {
        foreach ($keys as $key) {
            try {
                $this->stores->named($store)->delete($key);
            } catch (StorageException $e) {
                $this->logger->warning('A file could not be removed from storage yet; cron will try again.', ['store' => $store, 'key' => $key, 'error' => $e->getMessage()]);
                try {
                    $this->db->insert('file_deletions', ['store' => $store, 'file_key' => $key, 'attempts' => 1, 'created_at' => $this->clock->timestamp()]);
                } catch (UniqueConstraintViolation) {
                    // Already waiting.
                }
            }
        }
    }

    /**
     * Tries again to remove the files that could not be removed before.
     *
     * @return int how many were removed
     */
    public function retry(): int
    {
        $removed = 0;
        foreach ($this->db->select('SELECT id, store, file_key FROM file_deletions ORDER BY id LIMIT ' . self::BATCH) as $row) {
            if (!in_array($row['store'], self::STORES, true) || !Keys::valid((string) $row['file_key'])) {
                // Nothing this board wrote: there is nothing to remove.
                $this->db->delete('file_deletions', ['id' => (int) $row['id']]);
                continue;
            }
            try {
                $this->stores->named((string) $row['store'])->delete((string) $row['file_key']);
            } catch (StorageException $e) {
                $this->db->execute('UPDATE file_deletions SET attempts = attempts + 1 WHERE id = ?', [(int) $row['id']]);
                $this->logger->warning('Files still cannot be removed from storage.', ['store' => $row['store'], 'error' => $e->getMessage()]);
                // The store is still out of reach: the rest waits for the next run.
                break;
            }
            $this->db->delete('file_deletions', ['id' => (int) $row['id']]);
            $removed++;
        }
        return $removed;
    }

    /** How many files wait to be removed. */
    public function waiting(): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM file_deletions');
    }
}
