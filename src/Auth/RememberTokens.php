<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Database\Connection;
use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Kernel\Clock;
use Inferno\Support\Token;

/**
 * "Stay logged in" tokens using the split selector/validator scheme:
 * the selector locates the row (no timing side channel on lookup), the
 * validator is compared as a hash in constant time.
 *
 * The validator rotates on every use while the selector (the "series")
 * stays the same, so a replayed, already-rotated validator reveals that the
 * cookie was copied: every token of the member is then revoked. The
 * immediately previous validator remains acceptable for a short grace
 * period so that parallel requests (a browser restoring several tabs) do
 * not trigger a false alarm.
 */
final class RememberTokens
{
    public const string COOKIE = 'inferno_remember';
    private const int GRACE_SECONDS = 60;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        #[FromConfig('security.session.remember_days')] private readonly int $days = 30,
    ) {
    }

    /** @return array{value: string, expires: int} cookie value and expiry */
    public function issue(int $userId, string $userAgent): array
    {
        $selector = bin2hex(random_bytes(12));
        $validator = Token::generate(32);
        $now = $this->clock->timestamp();
        $expires = $now + $this->days * 86400;

        $this->db->insert('remember_tokens', [
            'selector' => $selector,
            'validator_hash' => Token::hash($validator),
            'user_id' => $userId,
            'user_agent' => mb_substr($userAgent, 0, 255),
            'created_at' => $now,
            'last_used_at' => $now,
            'expires_at' => $expires,
        ], idColumn: null);

        return ['value' => $selector . ':' . $validator, 'expires' => $expires];
    }

    /**
     * Validates a cookie value. Returns the member id and, unless the cookie
     * was accepted during the grace period, a rotated cookie value.
     *
     * @return array{user_id: int, value: ?string, expires: int}|null
     */
    public function consume(string $cookie, string $userAgent): ?array
    {
        if (preg_match('/^([a-f0-9]{24}):([A-Za-z0-9_-]{43})$/', $cookie, $m) !== 1) {
            return null;
        }
        [, $selector, $validator] = $m;

        $row = $this->db->first(
            'SELECT user_id, validator_hash, previous_hash, rotated_at, expires_at FROM remember_tokens WHERE selector = ?',
            [$selector],
        );
        if ($row === null) {
            return null;
        }
        $now = $this->clock->timestamp();
        if ((int) $row['expires_at'] < $now) {
            $this->db->delete('remember_tokens', ['selector' => $selector]);
            return null;
        }

        $presented = Token::hash($validator);
        if (hash_equals((string) $row['validator_hash'], $presented)) {
            $fresh = Token::generate(32);
            $expires = $now + $this->days * 86400;
            $this->db->update('remember_tokens', [
                'validator_hash' => Token::hash($fresh),
                'previous_hash' => $presented,
                'rotated_at' => $now,
                'last_used_at' => $now,
                'expires_at' => $expires,
                'user_agent' => mb_substr($userAgent, 0, 255),
            ], ['selector' => $selector]);
            return ['user_id' => (int) $row['user_id'], 'value' => $selector . ':' . $fresh, 'expires' => $expires];
        }

        if ((string) $row['previous_hash'] !== '' && hash_equals((string) $row['previous_hash'], $presented)
            && $now - (int) $row['rotated_at'] <= self::GRACE_SECONDS) {
            // A parallel request raced the rotation; the browser already holds the new value.
            return ['user_id' => (int) $row['user_id'], 'value' => null, 'expires' => (int) $row['expires_at']];
        }

        // Known series, stale validator: the cookie was stolen and used elsewhere.
        $this->revokeAll((int) $row['user_id']);
        return null;
    }

    public function revoke(string $cookie): void
    {
        $selector = strstr($cookie, ':', true);
        if ($selector !== false && preg_match('/^[a-f0-9]{24}$/', $selector) === 1) {
            $this->db->delete('remember_tokens', ['selector' => $selector]);
        }
    }

    public function revokeAll(int $userId): void
    {
        $this->db->delete('remember_tokens', ['user_id' => $userId]);
    }

    public function collectGarbage(): int
    {
        return $this->db->execute('DELETE FROM remember_tokens WHERE expires_at < ?', [$this->clock->timestamp()]);
    }
}
