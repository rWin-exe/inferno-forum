<?php

declare(strict_types=1);

namespace Inferno\Security;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Time\Duration;

/**
 * Fixed-window rate limiter backed by the database, so limits hold across
 * all PHP workers and servers.
 */
final class RateLimiter
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Records one hit. Returns the time to wait when the limit is now
     * exceeded, or null while within the limit.
     */
    public function hit(string $bucket, int $limit, Duration $window): ?Duration
    {
        $now = $this->clock->timestamp();
        $row = $this->db->first('SELECT hits, window_started_at FROM rate_limits WHERE bucket = ?', [$bucket]);

        if ($row === null || (int) $row['window_started_at'] + $window->seconds <= $now) {
            $this->db->upsert('rate_limits', [
                'bucket' => $bucket,
                'hits' => 1,
                'window_started_at' => $now,
                'expires_at' => $now + $window->seconds,
            ], ['bucket']);
            return $limit < 1 ? $window : null;
        }

        $this->db->execute('UPDATE rate_limits SET hits = hits + 1 WHERE bucket = ?', [$bucket]);
        $hits = (int) $row['hits'] + 1;
        return $hits > $limit ? Duration::fromSeconds((int) $row['window_started_at'] + $window->seconds - $now) : null;
    }

    /**
     * Takes one of the bucket's slots before the attempt it stands for, in
     * one statement, so parallel attempts cannot all pass a check made
     * before any of them is counted. Returns the time to wait when no slot
     * is free (nothing is taken then), or null when a slot was taken.
     * Pair a success with refund() where it should not count.
     */
    public function consume(string $bucket, int $limit, Duration $window): ?Duration
    {
        if ($limit < 1) {
            return $window;
        }
        $now = $this->clock->timestamp();
        for ($try = 0; $try < 3; $try++) {
            // A slot in the running window.
            if ($this->db->execute(
                'UPDATE rate_limits SET hits = hits + 1 WHERE bucket = ? AND window_started_at > ? AND hits < ?',
                [$bucket, $now - $window->seconds, $limit],
            ) === 1) {
                return null;
            }
            // The window ran out: the first attempt starts a new one.
            if ($this->db->execute(
                'UPDATE rate_limits SET hits = 1, window_started_at = ?, expires_at = ? WHERE bucket = ? AND window_started_at <= ?',
                [$now, $now + $window->seconds, $bucket, $now - $window->seconds],
            ) === 1) {
                return null;
            }
            if ($this->db->insertIgnore('rate_limits', ['bucket' => $bucket, 'hits' => 1, 'window_started_at' => $now, 'expires_at' => $now + $window->seconds], ['bucket'])) {
                return null;
            }
            $started = $this->db->scalar('SELECT window_started_at FROM rate_limits WHERE bucket = ?', [$bucket]);
            if ($started !== null && (int) $started > $now - $window->seconds
                && (int) $this->db->scalar('SELECT hits FROM rate_limits WHERE bucket = ?', [$bucket]) >= $limit) {
                return Duration::fromSeconds(max(1, (int) $started + $window->seconds - $now));
            }
            // Another request changed the row in between: look again.
        }
        return Duration::fromSeconds(1);
    }

    /**
     * Claims a key that may be used once within the given time, such as a
     * solved registration check. Of two requests with the same key at the
     * same moment, only one gets true.
     */
    public function once(string $key, Duration $lifetime): bool
    {
        $now = $this->clock->timestamp();
        // A claim that expired may be claimed again.
        $this->db->execute('DELETE FROM rate_limits WHERE bucket = ? AND expires_at < ?', [$key, $now]);
        return $this->db->insertIgnore('rate_limits', ['bucket' => $key, 'hits' => 1, 'window_started_at' => $now, 'expires_at' => $now + $lifetime->seconds], ['bucket']);
    }

    /** Gives back a slot taken by consume(), for an attempt that should not count. */
    public function refund(string $bucket): void
    {
        $this->db->execute('UPDATE rate_limits SET hits = hits - 1 WHERE bucket = ? AND hits > 0', [$bucket]);
    }

    public function clear(string $bucket): void
    {
        $this->db->delete('rate_limits', ['bucket' => $bucket]);
    }

    public function collectGarbage(): int
    {
        return $this->db->execute('DELETE FROM rate_limits WHERE expires_at < ?', [$this->clock->timestamp()]);
    }

    /** Builds a bucket name; long/unsafe parts are hashed. */
    public static function bucket(string $action, string $subject): string
    {
        return $action . ':' . (preg_match('/^[A-Za-z0-9.:_-]{1,64}$/', $subject) === 1 ? $subject : hash('sha256', $subject));
    }
}
