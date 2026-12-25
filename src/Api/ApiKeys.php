<?php

declare(strict_types=1);

namespace Inferno\Api;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;

/**
 * API keys: "ifb_" and 43 random base64url characters (256 bits). Only a
 * SHA-256 hash is stored, so the key is shown once, when it is created.
 */
final readonly class ApiKeys
{
    public const string PREFIX = 'ifb_';

    public function __construct(
        private Connection $db,
        private Clock $clock,
    ) {
    }

    /**
     * @param list<ApiScope> $scopes
     * @param bool $selfService made by the member on their account page
     * @return array{0: string, 1: int} the key (only now) and its id
     */
    public function create(string $name, int $userId, array $scopes, int $expiresAt, int $createdBy, bool $selfService = false): array
    {
        $key = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $id = $this->db->insert('api_keys', [
            'name' => $name,
            'user_id' => $userId,
            'key_prefix' => substr($key, 0, 12),
            'key_hash' => hash('sha256', $key),
            'scopes' => implode(',', array_map(static fn (ApiScope $s): string => $s->value, $scopes)),
            'created_by' => $createdBy,
            'created_at' => $this->clock->timestamp(),
            'expires_at' => $expiresAt,
            'self_service' => $selfService,
        ]);
        return [$key, $id];
    }

    /** The key a request presents, if it exists (usable or not). */
    public function findByToken(string $token): ?ApiKey
    {
        if (!str_starts_with($token, self::PREFIX) || strlen($token) > 100) {
            return null;
        }
        $row = $this->db->first('SELECT * FROM api_keys WHERE key_hash = ?', [hash('sha256', $token)]);
        return $row === null ? null : ApiKey::fromRow($row);
    }

    public function find(int $id): ?ApiKey
    {
        $row = $this->db->first('SELECT * FROM api_keys WHERE id = ?', [$id]);
        return $row === null ? null : ApiKey::fromRow($row);
    }

    /**
     * @return list<array{key: ApiKey, username: string}>
     */
    public function all(): array
    {
        return array_map(static fn (array $row): array => ['key' => ApiKey::fromRow($row), 'username' => (string) ($row['username'] ?? '')], $this->db->select(
            'SELECT k.*, u.username FROM api_keys k LEFT JOIN users u ON u.id = k.user_id ORDER BY k.revoked_at, k.created_at DESC, k.id DESC',
        ));
    }

    /**
     * The keys that act as a member and have not been revoked, newest first:
     * the member's own and those administrators made for the account.
     *
     * @return list<ApiKey>
     */
    public function forMember(int $userId): array
    {
        return array_map(ApiKey::fromRow(...), $this->db->select(
            'SELECT * FROM api_keys WHERE user_id = ? AND revoked_at = 0 ORDER BY created_at DESC, id DESC',
            [$userId],
        ));
    }

    /** Keys that act as the member and still work: all of them, or only those the member made. */
    public function activeCount(int $userId, bool $selfServiceOnly = false): int
    {
        return (int) $this->db->scalar(
            'SELECT COUNT(*) FROM api_keys WHERE user_id = ? AND revoked_at = 0 AND (expires_at = 0 OR expires_at > ?)' . ($selfServiceOnly ? ' AND self_service = ?' : ''),
            $selfServiceOnly ? [$userId, $this->clock->timestamp(), true] : [$userId, $this->clock->timestamp()],
        );
    }

    /** Records use, at most once a minute per key. */
    public function touch(ApiKey $key): void
    {
        $now = $this->clock->timestamp();
        if ($now - $key->lastUsedAt >= 60) {
            $this->db->update('api_keys', ['last_used_at' => $now], ['id' => $key->id]);
        }
    }

    public function revoke(int $id): void
    {
        $this->db->execute('UPDATE api_keys SET revoked_at = ? WHERE id = ? AND revoked_at = 0', [$this->clock->timestamp(), $id]);
    }

    /** Revokes a key that acts as this member; false if there is no such key, or it was revoked already. */
    public function revokeFor(int $userId, int $id): bool
    {
        return $this->db->execute('UPDATE api_keys SET revoked_at = ? WHERE id = ? AND user_id = ? AND revoked_at = 0', [$this->clock->timestamp(), $id, $userId]) > 0;
    }
}
