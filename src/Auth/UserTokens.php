<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Support\Token;
use Time\Duration;

/**
 * Single-use, expiring tokens (password reset, e-mail confirmation).
 * Only the SHA-256 digest is stored.
 */
final readonly class UserTokens
{
    public const string PASSWORD_RESET = 'password_reset';
    public const string EMAIL_VERIFY = 'email_verify';
    /** A link that confirms it is the member, for an account without a password (see ConfirmController). */
    public const string CONFIRM = 'confirm';

    public function __construct(
        private Connection $db,
        private Clock $clock,
    ) {
    }

    /** Issues a new token, replacing earlier ones of the same purpose. */
    public function issue(int $userId, string $purpose, Duration $lifetime, string $payload = ''): string
    {
        $token = Token::generate(32);
        $now = $this->clock->timestamp();
        $this->db->transaction(function (Connection $db) use ($userId, $purpose, $token, $now, $lifetime, $payload): void {
            $db->delete('user_tokens', ['user_id' => $userId, 'purpose' => $purpose]);
            $db->insert('user_tokens', [
                'token_hash' => Token::hash($token),
                'user_id' => $userId,
                'purpose' => $purpose,
                'payload' => mb_substr($payload, 0, 255),
                'created_at' => $now,
                'expires_at' => $now + $lifetime->seconds,
            ], idColumn: null);
        });
        return $token;
    }

    /**
     * @return array{user_id: int, payload: string}|null
     */
    public function peek(string $token, string $purpose): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            return null;
        }
        $row = $this->db->first(
            'SELECT user_id, payload FROM user_tokens WHERE token_hash = ? AND purpose = ? AND expires_at >= ?',
            [Token::hash($token), $purpose, $this->clock->timestamp()],
        );
        return $row === null ? null : ['user_id' => (int) $row['user_id'], 'payload' => (string) $row['payload']];
    }

    /**
     * Validates and deletes the token (single use).
     *
     * @return array{user_id: int, payload: string}|null
     */
    public function consume(string $token, string $purpose): ?array
    {
        $data = $this->peek($token, $purpose);
        if ($data !== null && $this->db->delete('user_tokens', ['token_hash' => Token::hash($token)]) === 1) {
            return $data;
        }
        return null;
    }

    public function revokeAll(int $userId, string $purpose): void
    {
        $this->db->delete('user_tokens', ['user_id' => $userId, 'purpose' => $purpose]);
    }
}
