<?php

declare(strict_types=1);

namespace Inferno\System;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;

/**
 * Work that runs on one server at a time, however many share the database:
 * a row in "leases" names its holder and when it runs out. Whoever finds it
 * free, or run out, takes it; the holder gives it back when done, and a
 * holder that dies frees it by running out. Each step is one statement, so
 * two servers asking at once cannot both get it.
 */
final readonly class Leases
{
    public function __construct(private Connection $db, private Clock $clock)
    {
    }

    /**
     * Takes the lease for this long, or returns null while someone else
     * holds it.
     *
     * @return non-empty-string|null the token to give it back with
     */
    public function acquire(string $name, int $seconds): ?string
    {
        $token = bin2hex(random_bytes(16));
        $now = $this->clock->timestamp();
        // One that ran out is taken over; a missing one is made.
        if ($this->db->execute('UPDATE leases SET holder = ?, expires_at = ? WHERE name = ? AND expires_at <= ?', [$token, $now + $seconds, $name, $now]) === 1) {
            return $token;
        }
        return $this->db->insertIgnore('leases', ['name' => $name, 'holder' => $token, 'expires_at' => $now + $seconds], ['name']) ? $token : null;
    }

    /** Whether someone holds it now. */
    public function isHeld(string $name): bool
    {
        return $this->db->scalar('SELECT 1 FROM leases WHERE name = ? AND expires_at > ?', [$name, $this->clock->timestamp()]) !== null;
    }

    /** Gives it back, unless it ran out and someone else holds it by now. */
    public function release(string $name, string $token): void
    {
        $this->db->execute('DELETE FROM leases WHERE name = ? AND holder = ?', [$name, $token]);
    }
}
