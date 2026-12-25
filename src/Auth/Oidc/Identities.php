<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

use Inferno\Database\Connection;
use Inferno\Database\UniqueConstraintViolation;
use Inferno\Kernel\Clock;

/**
 * Which member each provider identity (provider and subject) belongs to.
 * Identities are only ever linked deliberately: by a member who is signed
 * in and confirmed their password, or when an account is created through
 * the provider. Never by a matching e-mail address.
 */
final readonly class Identities
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
    ) {
    }

    public function owner(int $providerId, string $subject): ?int
    {
        $userId = $this->db->scalar('SELECT user_id FROM user_identities WHERE provider_id = ? AND subject = ?', [$providerId, $subject]);
        return $userId !== null ? (int) $userId : null;
    }

    /**
     * @return bool false when the identity already belongs to someone, or
     *              the member already has another account at this provider
     */
    public function link(int $providerId, string $subject, int $userId, string $email): bool
    {
        $now = $this->clock->timestamp();
        try {
            $this->db->insert('user_identities', [
                'provider_id' => $providerId,
                'subject' => $subject,
                'user_id' => $userId,
                'email' => mb_substr($email, 0, 254),
                'created_at' => $now,
                'last_used_at' => $now,
            ]);
            return true;
        } catch (UniqueConstraintViolation) {
            return false;
        }
    }

    /** Notes a sign-in, with the address the provider gave this time (if any). */
    public function touch(int $providerId, string $subject, string $email): void
    {
        $this->db->update('user_identities', [
            'last_used_at' => $this->clock->timestamp(),
            ...($email !== '' ? ['email' => mb_substr($email, 0, 254)] : []),
        ], ['provider_id' => $providerId, 'subject' => $subject]);
    }

    /**
     * The providers a member has connected.
     *
     * @return list<array{provider_id: int, email: string, created_at: int, last_used_at: int}>
     */
    public function forUser(int $userId): array
    {
        return array_map(static fn (array $row): array => [
            'provider_id' => (int) $row['provider_id'],
            'email' => (string) $row['email'],
            'created_at' => (int) $row['created_at'],
            'last_used_at' => (int) $row['last_used_at'],
        ], $this->db->select('SELECT provider_id, email, created_at, last_used_at FROM user_identities WHERE user_id = ? ORDER BY id', [$userId]));
    }

    /** How many switched-on providers the member can sign in with. */
    public function usableCountFor(int $userId): int
    {
        return (int) $this->db->scalar(
            'SELECT COUNT(*) FROM user_identities i JOIN auth_providers p ON p.id = i.provider_id WHERE i.user_id = ? AND p.is_enabled = ?',
            [$userId, true],
        );
    }

    /** Whether the member has connected an account at this provider. */
    public function has(int $userId, int $providerId): bool
    {
        return $this->db->scalar('SELECT 1 FROM user_identities WHERE user_id = ? AND provider_id = ?', [$userId, $providerId]) !== null;
    }

    public function unlink(int $userId, int $providerId): bool
    {
        return $this->db->delete('user_identities', ['user_id' => $userId, 'provider_id' => $providerId]) > 0;
    }
}
