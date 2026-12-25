<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Security\Keyring;
use SensitiveParameter;

/**
 * The sign-in providers administrators set up. Client secrets are stored
 * encrypted with a key derived from app.key and are never shown again; a
 * provider whose secret can no longer be read (app.key was replaced) needs
 * it entered anew.
 */
final readonly class Providers
{
    public const int NAME_MAX = 40;
    public const string DEFAULT_SCOPES = 'openid email profile';

    public function __construct(
        private Connection $db,
        private Keyring $keyring,
        private Clock $clock,
    ) {
    }

    /**
     * @return list<Provider>
     */
    public function all(): array
    {
        return array_map(Provider::fromRow(...), $this->db->select('SELECT * FROM auth_providers ORDER BY display_order, id'));
    }

    /**
     * The providers members can sign in with, in the order they are shown.
     *
     * @return list<Provider>
     */
    public function enabled(): array
    {
        return array_map(Provider::fromRow(...), $this->db->select('SELECT * FROM auth_providers WHERE is_enabled = ? ORDER BY display_order, id', [true]));
    }

    public function find(int $id): ?Provider
    {
        $row = $this->db->first('SELECT * FROM auth_providers WHERE id = ?', [$id]);
        return $row !== null ? Provider::fromRow($row) : null;
    }

    public function findEnabled(int $id): ?Provider
    {
        $provider = $this->find($id);
        return $provider !== null && $provider->enabled ? $provider : null;
    }

    /** The provider of a kind that a board has only once: GitHub and Discord are one service each. */
    public function only(ProviderKind $kind): ?Provider
    {
        if ($kind === ProviderKind::OpenId) {
            return null;
        }
        $row = $this->db->first('SELECT * FROM auth_providers WHERE kind = ? ORDER BY id', [$kind->value]);
        return $row !== null ? Provider::fromRow($row) : null;
    }

    /** The client secret in plain text, or '' when it cannot be read any more, or was never entered. */
    public function secret(Provider $provider): string
    {
        return $provider->encryptedSecret === '' ? '' : $this->keyring->decrypt('oidc', $provider->encryptedSecret) ?? '';
    }

    /**
     * @param array{name: string, issuer: string, client_id: string, scopes: string, is_enabled: bool, allow_registration: bool, display_order: int} $values
     */
    public function create(ProviderKind $kind, array $values, #[SensitiveParameter] string $secret): int
    {
        return $this->db->insert('auth_providers', [
            'kind' => $kind->value,
            ...$values,
            'client_secret' => $this->keyring->encrypt('oidc', $secret),
            'created_at' => $this->clock->timestamp(),
        ]);
    }

    /**
     * The entry that imported connections belong to: the board's own for that service, or a new
     * one that is switched off until an administrator enters its client (see Provider::isSetUp()).
     */
    public function forImport(ProviderKind $kind, string $name = '', string $issuer = ''): int
    {
        $issuer = $kind->metadata()->issuer ?? $issuer;
        $id = $this->db->scalar('SELECT id FROM auth_providers WHERE kind = ? AND issuer = ? ORDER BY id', [$kind->value, $issuer]);
        return $id !== null ? (int) $id : $this->db->insert('auth_providers', [
            'kind' => $kind->value,
            'name' => $name !== '' ? $name : $kind->defaultName(),
            'issuer' => $issuer,
            'client_id' => '',
            'client_secret' => '',
            'scopes' => $kind->scopes(),
            'is_enabled' => false,
            'allow_registration' => false,
            'display_order' => 0,
            'created_at' => $this->clock->timestamp(),
        ]);
    }

    /**
     * Saves a provider. A new issuer means new people: the subjects members
     * were linked with belonged to the old one, so those links are removed
     * and members connect the provider again.
     *
     * @param array{name: string, issuer: string, client_id: string, scopes: string, is_enabled: bool, allow_registration: bool, display_order: int} $values
     * @param string|null $secret null keeps the stored one
     */
    public function update(Provider $provider, array $values, #[SensitiveParameter] ?string $secret): void
    {
        $this->db->transaction(function (Connection $db) use ($provider, $values, $secret): void {
            $db->update('auth_providers', [
                ...$values,
                ...($secret !== null ? ['client_secret' => $this->keyring->encrypt('oidc', $secret)] : []),
            ], ['id' => $provider->id]);
            if ($values['issuer'] !== $provider->issuer) {
                $db->delete('user_identities', ['provider_id' => $provider->id]);
            }
        });
    }

    public function delete(int $id): void
    {
        $this->db->transaction(static function (Connection $db) use ($id): void {
            $db->delete('user_identities', ['provider_id' => $id]);
            $db->delete('auth_providers', ['id' => $id]);
        });
    }

    /**
     * How many members have connected each provider.
     *
     * @return array<int, int>
     */
    public function memberCounts(): array
    {
        $counts = [];
        foreach ($this->db->select('SELECT provider_id, COUNT(*) AS members FROM user_identities GROUP BY provider_id') as $row) {
            $counts[(int) $row['provider_id']] = (int) $row['members'];
        }
        return $counts;
    }

    /**
     * Scopes as the provider expects them: space-separated, "openid" first,
     * each made of the characters RFC 6749 allows.
     */
    public static function normalizeScopes(string $scopes): string
    {
        $list = array_filter(
            preg_split('/\s+/', trim($scopes)) ?: [],
            static fn (string $scope): bool => preg_match('/^[\x21\x23-\x5b\x5d-\x7e]{1,64}$/', $scope) === 1,
        );
        return implode(' ', array_slice(array_values(array_unique(['openid', ...$list])), 0, 12));
    }
}
