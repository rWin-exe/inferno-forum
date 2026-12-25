<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

/** A sign-in provider an administrator set up. */
final readonly class Provider
{
    public function __construct(
        public int $id,
        public ProviderKind $kind,
        public string $name,
        public string $issuer,
        public string $clientId,
        /** Encrypted with the 'oidc' key; see Providers::secret(). */
        public string $encryptedSecret,
        public string $scopes,
        public bool $enabled,
        public bool $allowRegistration,
        public int $displayOrder,
        public int $createdAt,
    ) {
    }

    /** Whether the provider has a client; an import can add one without, for the accounts members had connected. */
    public function isSetUp(): bool
    {
        return $this->clientId !== '' && $this->encryptedSecret !== '';
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            ProviderKind::from((string) $row['kind']),
            (string) $row['name'],
            (string) $row['issuer'],
            (string) $row['client_id'],
            (string) $row['client_secret'],
            (string) $row['scopes'],
            (bool) $row['is_enabled'],
            (bool) $row['allow_registration'],
            (int) $row['display_order'],
            (int) $row['created_at'],
        );
    }
}
