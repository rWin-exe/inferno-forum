<?php

declare(strict_types=1);

namespace Inferno\Api;

final readonly class ApiKey
{
    /**
     * @param list<ApiScope> $scopes
     */
    public function __construct(
        public int $id,
        public string $name,
        public int $userId,
        public string $prefix,
        public array $scopes,
        public int $createdAt,
        public int $lastUsedAt,
        public int $expiresAt,
        public int $revokedAt,
        /** Made by the member on their account page, not by an administrator. */
        public bool $selfService = false,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['name'],
            (int) $row['user_id'],
            (string) $row['key_prefix'],
            array_values(array_filter(array_map(ApiScope::tryFrom(...), explode(',', (string) $row['scopes'])))),
            (int) $row['created_at'],
            (int) $row['last_used_at'],
            (int) $row['expires_at'],
            (int) $row['revoked_at'],
            (bool) ($row['self_service'] ?? false),
        );
    }

    public function allows(ApiScope $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function isUsable(int $now): bool
    {
        return $this->revokedAt === 0 && !$this->hasExpired($now);
    }

    public function hasExpired(int $now): bool
    {
        return $this->expiresAt > 0 && $this->expiresAt <= $now;
    }
}
