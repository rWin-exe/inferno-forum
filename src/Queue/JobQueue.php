<?php

declare(strict_types=1);

namespace Inferno\Queue;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Support\Value;

/**
 * Work that can wait a little or must survive a failure (e-mail now; push
 * and webhooks later), stored in the jobs table.
 *
 * Any number of workers can run: a job is claimed by an update that only
 * one of them can win. A job whose worker died is picked up again after ten
 * minutes. Failed attempts are retried with growing pauses; after the last
 * one the job stays as failed, with its error, until an administrator
 * retries it or it is cleaned up a month later.
 */
final class JobQueue
{
    public const int MAX_ATTEMPTS = 5;
    private const int STALE_SECONDS = 600;
    private const int FAILED_KEEP_SECONDS = 30 * 86_400;

    private bool $pushed = false;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function push(string $type, array $payload, int $delaySeconds = 0, string $queue = 'default'): int
    {
        $now = $this->clock->timestamp();
        $this->pushed = true;
        return $this->db->insert('jobs', [
            'queue' => $queue,
            'job_type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'attempts' => 0,
            'available_at' => $now + max(0, $delaySeconds),
            'reserved_at' => 0,
            'failed_at' => 0,
            'created_at' => $now,
        ]);
    }

    /** Whether this request added jobs (they are then worked off after the response). */
    public function pushedJobs(): bool
    {
        return $this->pushed;
    }

    /** Claims the next due job, or returns null when there is none. */
    public function reserve(string $queue = 'default'): ?Job
    {
        $now = $this->clock->timestamp();
        $stale = $now - self::STALE_SECONDS;
        for ($try = 0; $try < 5; $try++) {
            $row = $this->db->first(
                'SELECT id, job_type, payload, attempts FROM jobs
                 WHERE queue = ? AND failed_at = 0 AND available_at <= ? AND (reserved_at = 0 OR reserved_at < ?)
                 ORDER BY available_at, id LIMIT 1',
                [$queue, $now, $stale],
            );
            if ($row === null) {
                return null;
            }
            // Only one worker's update can match; the others try the next job.
            $claimed = $this->db->execute(
                'UPDATE jobs SET reserved_at = ?, attempts = attempts + 1 WHERE id = ? AND failed_at = 0 AND (reserved_at = 0 OR reserved_at < ?)',
                [$now, (int) $row['id'], $stale],
            );
            if ($claimed === 1) {
                return new Job((int) $row['id'], (string) $row['job_type'], Value::map(json_decode((string) $row['payload'], true)), (int) $row['attempts'] + 1);
            }
        }
        return null;
    }

    public function complete(Job $job): void
    {
        $this->db->delete('jobs', ['id' => $job->id]);
    }

    /**
     * A failed attempt: try again later, or give up after the last attempt.
     *
     * @param list<int>|null $delays the handler's own pauses before each retry; the queue's otherwise
     */
    public function release(Job $job, string $error, ?array $delays = null): void
    {
        $now = $this->clock->timestamp();
        $error = mb_substr($error, 0, 2000);
        if ($job->attempts >= ($delays === null ? self::MAX_ATTEMPTS : count($delays) + 1)) {
            $this->db->update('jobs', ['failed_at' => $now, 'reserved_at' => 0, 'last_error' => $error], ['id' => $job->id]);
            return;
        }
        // 1, 2, 4, 8 minutes, unless the handler says otherwise.
        $this->db->update('jobs', [
            'available_at' => $now + ($delays[$job->attempts - 1] ?? 60 * 2 ** ($job->attempts - 1)),
            'reserved_at' => 0,
            'last_error' => $error,
        ], ['id' => $job->id]);
    }

    /**
     * @return array{pending: int, failed: int}
     */
    public function stats(): array
    {
        return [
            'pending' => (int) $this->db->scalar('SELECT COUNT(*) FROM jobs WHERE failed_at = 0'),
            'failed' => (int) $this->db->scalar('SELECT COUNT(*) FROM jobs WHERE failed_at > 0'),
        ];
    }

    /** When the job that has waited longest became due, or null when none is waiting. */
    public function oldestWaitingSince(): ?int
    {
        $since = $this->db->scalar('SELECT MIN(available_at) FROM jobs WHERE failed_at = 0 AND available_at <= ?', [$this->clock->timestamp()]);
        return $since === null ? null : (int) $since;
    }

    /** Puts failed jobs back in line; returns how many. */
    public function retryFailed(): int
    {
        return $this->db->execute(
            'UPDATE jobs SET failed_at = 0, attempts = 0, reserved_at = 0, available_at = ? WHERE failed_at > 0',
            [$this->clock->timestamp()],
        );
    }

    public function pruneFailed(): int
    {
        return $this->db->execute('DELETE FROM jobs WHERE failed_at > 0 AND failed_at < ?', [$this->clock->timestamp() - self::FAILED_KEEP_SECONDS]);
    }
}
