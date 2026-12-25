<?php

declare(strict_types=1);

namespace Inferno\Security\WebAuthn;

/** A credential that passed registration, ready to be stored. */
final readonly class NewCredential
{
    /**
     * @param list<string> $transports
     */
    public function __construct(
        public string $id,
        public string $publicKey,
        public int $algorithm,
        public int $signCount,
        public bool $backupEligible,
        public bool $backedUp,
        public array $transports,
    ) {
    }
}
