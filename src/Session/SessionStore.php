<?php

declare(strict_types=1);

namespace Inferno\Session;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Support\Token;
use Inferno\Support\Value;

/**
 * Database-backed session persistence with lazy writes: an unchanged
 * session is only touched once per TOUCH_INTERVAL seconds.
 */
final class SessionStore
{
    /** The name of its cookie, as Cookie::nameFor() completes it. */
    public const string COOKIE = 'inferno_session';
    private const int TOUCH_INTERVAL = 60;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    public function load(string $token): ?Session
    {
        if (strlen($token) < 32 || strlen($token) > 128 || preg_match('/^[A-Za-z0-9_-]+$/', $token) !== 1) {
            return null;
        }

        $row = $this->db->first(
            'SELECT data, last_activity_at, expires_at FROM sessions WHERE id = ?',
            [Token::hash($token)],
        );
        if ($row === null || (int) $row['expires_at'] < $this->clock->timestamp()) {
            return null;
        }

        return new Session($token, Value::map(json_decode((string) ($row['data'] ?? '{}'), true)), isNew: false, lastActivityAt: (int) $row['last_activity_at']);
    }

    /**
     * Persists the session if needed. Returns false when nothing was stored
     * (e.g. an empty guest session), in which case no cookie should be set.
     */
    public function save(Session $session, int $lifetimeSeconds, string $ip, string $userAgent): bool
    {
        $now = $this->clock->timestamp();

        if ($session->previousToken !== null) {
            $this->db->delete('sessions', ['id' => Token::hash($session->previousToken)]);
        }

        if ($session->isEmpty()) {
            // An empty session is no session: never store one, drop it if it existed.
            if (!$session->isNew || $session->regenerated) {
                $this->db->delete('sessions', ['id' => Token::hash($session->token)]);
            }
            return false;
        }

        if (!$session->dirty && !$session->isNew && $now - $session->lastActivityAt < self::TOUCH_INTERVAL) {
            return true;
        }

        if (!$session->dirty && !$session->isNew && !$session->regenerated) {
            $this->db->update('sessions', [
                'last_activity_at' => $now,
                'expires_at' => $now + $lifetimeSeconds,
            ], ['id' => Token::hash($session->token)]);
            return true;
        }

        $this->db->upsert('sessions', [
            'id' => Token::hash($session->token),
            'user_id' => $session->userId(),
            'data' => json_encode($session->all(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'ip' => $ip,
            'user_agent' => mb_substr($userAgent, 0, 255),
            'created_at' => $now,
            'last_activity_at' => $now,
            'expires_at' => $now + $lifetimeSeconds,
        ], ['id'], ['user_id', 'data', 'ip', 'user_agent', 'last_activity_at', 'expires_at']);
        return true;
    }

    /**
     * Ends every session of a member (password change, "log out everywhere").
     */
    public function destroyForUser(int $userId, ?string $exceptToken = null): int
    {
        if ($exceptToken === null) {
            return $this->db->delete('sessions', ['user_id' => $userId]);
        }
        return $this->db->execute('DELETE FROM sessions WHERE user_id = ? AND id <> ?', [$userId, Token::hash($exceptToken)]);
    }

    /**
     * @return list<array{id: string, ip: string, user_agent: string, created_at: int, last_activity_at: int}>
     */
    public function forUser(int $userId): array
    {
        $rows = $this->db->select(
            'SELECT id, ip, user_agent, created_at, last_activity_at FROM sessions WHERE user_id = ? AND expires_at > ? ORDER BY last_activity_at DESC',
            [$userId, $this->clock->timestamp()],
        );
        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'ip' => (string) $row['ip'],
            'user_agent' => (string) $row['user_agent'],
            'created_at' => (int) $row['created_at'],
            'last_activity_at' => (int) $row['last_activity_at'],
        ], $rows);
    }

    public function destroyById(int $userId, string $hashedId): bool
    {
        return $this->db->delete('sessions', ['id' => $hashedId, 'user_id' => $userId]) > 0;
    }

    public function collectGarbage(): int
    {
        return $this->db->execute('DELETE FROM sessions WHERE expires_at < ?', [$this->clock->timestamp()]);
    }
}
