<?php

declare(strict_types=1);

namespace Inferno\Webhook;

/**
 * "X-Inferno-Signature: t=<unix time>,v1=<hex HMAC-SHA256 of "<t>.<body>">".
 * Receivers recompute the HMAC with their copy of the secret, compare in
 * constant time, and reject old timestamps, so a captured request cannot be
 * replayed later.
 */
final class WebhookSignature
{
    public const string HEADER = 'X-Inferno-Signature';
    /** How old a signature a receiver should still accept. */
    public const int TOLERANCE = 300;

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /** What a receiver does (used by the tests and documented in docs/API.md). */
    public static function verify(string $secret, string $header, string $body, int $now): bool
    {
        if (preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $header, $m) !== 1 || abs($now - (int) $m[1]) > self::TOLERANCE) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $m[1] . '.' . $body, $secret), $m[2]);
    }
}
