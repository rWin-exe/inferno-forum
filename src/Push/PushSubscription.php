<?php

declare(strict_types=1);

namespace Inferno\Push;

final readonly class PushSubscription
{
    public function __construct(
        public int $id,
        public int $userId,
        public string $endpoint,
        /** The browser's P-256 public key (65 bytes). */
        public string $publicKey,
        /** The browser's 16-byte auth secret. */
        public string $authSecret,
        public string $device,
        public int $createdAt,
        public int $lastSentAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['user_id'],
            (string) $row['endpoint'],
            Base64Url::decode((string) $row['public_key']) ?? '',
            Base64Url::decode((string) $row['auth_secret']) ?? '',
            (string) $row['device'],
            (int) $row['created_at'],
            (int) $row['last_sent_at'],
        );
    }
}
