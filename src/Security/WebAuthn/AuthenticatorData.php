<?php

declare(strict_types=1);

namespace Inferno\Security\WebAuthn;

use Inferno\Support\Bytes;

/**
 * The authenticator data of a WebAuthn response (§6.1): which site it is
 * for, what the authenticator checked, its signature counter and, at
 * registration, the new credential.
 */
final readonly class AuthenticatorData
{
    private const int USER_PRESENT = 0x01;
    private const int USER_VERIFIED = 0x04;
    private const int BACKUP_ELIGIBLE = 0x08;
    private const int BACKED_UP = 0x10;
    private const int ATTESTED_CREDENTIAL = 0x40;
    private const int EXTENSIONS = 0x80;

    private function __construct(
        public string $rpIdHash,
        public int $flags,
        public int $signCount,
        public ?string $credentialId,
        /** The credential's COSE public key, as encoded by the authenticator. */
        public ?string $publicKey,
    ) {
    }

    public static function parse(string $data): self
    {
        if (strlen($data) < 37) {
            throw new WebAuthnException('Authenticator data is too short.');
        }
        $flags = ord($data[32]);
        $signCount = Bytes::unsigned('N', substr($data, 33, 4));
        $offset = 37;
        $credentialId = null;
        $publicKey = null;

        if (($flags & self::ATTESTED_CREDENTIAL) !== 0) {
            if (strlen($data) < $offset + 18) {
                throw new WebAuthnException('Attested credential data is too short.');
            }
            $offset += 16; // AAGUID: identifies the authenticator model, not used here
            $length = Bytes::unsigned('n', substr($data, $offset, 2));
            $offset += 2;
            if ($length < 1 || $length > 1023 || strlen($data) < $offset + $length) {
                throw new WebAuthnException('Invalid credential id length.');
            }
            $credentialId = substr($data, $offset, $length);
            $offset += $length;
            $start = $offset;
            Cbor::decodeAt($data, $offset);
            $publicKey = substr($data, $start, $offset - $start);
        }
        if (($flags & self::EXTENSIONS) !== 0) {
            Cbor::decodeAt($data, $offset);
        }
        if ($offset !== strlen($data)) {
            throw new WebAuthnException('Unexpected data after the authenticator data.');
        }
        return new self(substr($data, 0, 32), $flags, (int) $signCount, $credentialId, $publicKey);
    }

    public function userPresent(): bool
    {
        return ($this->flags & self::USER_PRESENT) !== 0;
    }

    public function userVerified(): bool
    {
        return ($this->flags & self::USER_VERIFIED) !== 0;
    }

    public function backupEligible(): bool
    {
        return ($this->flags & self::BACKUP_ELIGIBLE) !== 0;
    }

    public function backedUp(): bool
    {
        return ($this->flags & self::BACKED_UP) !== 0;
    }
}
