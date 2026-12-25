<?php

declare(strict_types=1);

namespace Inferno\Support;

/**
 * Cryptographically secure token helpers.
 */
final class Token
{
    /** URL-safe base64 token with $bytes of entropy. */
    public static function generate(int $bytes = 32): string
    {
        if ($bytes < 1) {
            throw new \InvalidArgumentException('A token needs at least one byte.');
        }
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /** One-way digest used to store tokens at rest (sessions, resets, remember-me). */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
