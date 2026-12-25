<?php

declare(strict_types=1);

namespace Inferno\Security\WebAuthn;

use Inferno\Support\Value;

/**
 * The board as a WebAuthn relying party (W3C Web Authentication, level 3):
 * builds the options for the browser and verifies what comes back.
 *
 * Passkeys here are discoverable credentials with user verification, so a
 * passkey alone is a full sign-in (something the member has, unlocked by
 * something they know or are). Attestation is not requested: the board does
 * not restrict which authenticators members use.
 */
final readonly class RelyingParty
{
    private const array TRANSPORTS = ['usb', 'nfc', 'ble', 'internal', 'hybrid', 'smart-card'];
    private const int TIMEOUT_MS = 300_000;

    public function __construct(
        /** The host name passkeys are bound to. */
        public string $id,
        /** scheme://host[:port] that browsers report. */
        public string $origin,
        public string $name,
    ) {
    }

    public static function fromUrl(string $url, string $name): self
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? 'localhost'));
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        // An IPv6 host keeps its brackets in the origin but not as an id.
        return new self(trim($host, '[]'), $scheme . '://' . $host . $port, $name);
    }

    /**
     * Browsers offer passkeys only on a domain name (not an IP address) in a
     * secure context: HTTPS, or localhost during development.
     */
    public function supported(): bool
    {
        return filter_var($this->id, FILTER_VALIDATE_IP) === false
            && (str_starts_with($this->origin, 'https://') || $this->id === 'localhost' || str_ends_with($this->id, '.localhost'));
    }

    /**
     * @param list<string> $excludeIds base64url ids the member already has
     * @return array<string, mixed>
     */
    public function creationOptions(string $challenge, string $userHandle, string $userName, array $excludeIds): array
    {
        return [
            'challenge' => Base64Url::encode($challenge),
            'rp' => ['id' => $this->id, 'name' => $this->name],
            'user' => ['id' => Base64Url::encode($userHandle), 'name' => $userName, 'displayName' => $userName],
            'pubKeyCredParams' => array_map(static fn (int $alg): array => ['type' => 'public-key', 'alg' => $alg], CoseKey::SUPPORTED),
            'timeout' => self::TIMEOUT_MS,
            'excludeCredentials' => array_map(static fn (string $id): array => ['type' => 'public-key', 'id' => $id], $excludeIds),
            'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
            'attestation' => 'none',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function requestOptions(string $challenge): array
    {
        return [
            'challenge' => Base64Url::encode($challenge),
            'rpId' => $this->id,
            'timeout' => self::TIMEOUT_MS,
            'userVerification' => 'required',
            'allowCredentials' => [],
        ];
    }

    /**
     * Checks a new credential from navigator.credentials.create().
     *
     * @param array<array-key, mixed> $credential the PublicKeyCredential as JSON
     */
    public function verifyRegistration(array $credential, string $challenge): NewCredential
    {
        $response = self::response($credential);
        $this->checkClientData(Base64Url::decode($response['clientDataJSON'] ?? null), 'webauthn.create', $challenge);

        $attestation = Cbor::decode(Base64Url::decode($response['attestationObject'] ?? null));
        if (!is_array($attestation) || !is_string($attestation['fmt'] ?? null) || !is_string($attestation['authData'] ?? null)) {
            throw new WebAuthnException('Invalid attestation object.');
        }
        // "none" was requested; a statement in another format is not checked, as no
        // decision depends on the authenticator's make.
        $data = AuthenticatorData::parse($attestation['authData']);
        $this->checkAuthenticatorData($data);
        if ($data->credentialId === null || $data->publicKey === null) {
            throw new WebAuthnException('The response contains no credential.');
        }
        if (!hash_equals($data->credentialId, Base64Url::decode($credential['rawId'] ?? $credential['id'] ?? null))) {
            throw new WebAuthnException('The credential id does not match.');
        }
        $key = CoseKey::fromCbor($data->publicKey);

        $transports = is_array($response['transports'] ?? null) ? $response['transports'] : [];
        return new NewCredential(
            Base64Url::encode($data->credentialId),
            base64_encode($data->publicKey),
            $key->algorithm,
            $data->signCount,
            $data->backupEligible(),
            $data->backedUp(),
            array_values(array_intersect(self::TRANSPORTS, array_filter($transports, is_string(...)))),
        );
    }

    /**
     * Checks a sign-in from navigator.credentials.get() against the stored
     * credential and returns the authenticator data (for the new counter).
     *
     * @param array<array-key, mixed> $credential the PublicKeyCredential as JSON
     */
    public function verifyAssertion(array $credential, string $challenge, string $storedPublicKey, int $storedSignCount): AuthenticatorData
    {
        $response = self::response($credential);
        $clientData = Base64Url::decode($response['clientDataJSON'] ?? null);
        $this->checkClientData($clientData, 'webauthn.get', $challenge);

        $rawData = Base64Url::decode($response['authenticatorData'] ?? null);
        $data = AuthenticatorData::parse($rawData);
        $this->checkAuthenticatorData($data);

        $key = CoseKey::fromCbor((string) base64_decode($storedPublicKey, true));
        if (!$key->verify($rawData . hash('sha256', $clientData, true), Base64Url::decode($response['signature'] ?? null))) {
            throw new WebAuthnException('The signature is invalid.');
        }
        // A counter that does not grow suggests a cloned authenticator; synced passkeys always report 0.
        if (($data->signCount !== 0 || $storedSignCount !== 0) && $data->signCount <= $storedSignCount) {
            throw new WebAuthnException('The signature counter did not increase.');
        }
        return $data;
    }

    /**
     * @param array<array-key, mixed> $credential
     * @return array<string, mixed>
     */
    private static function response(array $credential): array
    {
        if (($credential['type'] ?? null) !== 'public-key' || !is_array($credential['response'] ?? null)) {
            throw new WebAuthnException('Not a public key credential.');
        }
        return Value::map($credential['response']);
    }

    private function checkClientData(string $json, string $type, string $challenge): void
    {
        $data = json_decode($json, true, 8);
        if (!is_array($data) || ($data['type'] ?? null) !== $type) {
            throw new WebAuthnException('Unexpected client data type.');
        }
        if (!is_string($data['challenge'] ?? null) || !hash_equals(Base64Url::encode($challenge), $data['challenge'])) {
            throw new WebAuthnException('The challenge does not match.');
        }
        if (($data['origin'] ?? null) !== $this->origin) {
            throw new WebAuthnException('The origin does not match.');
        }
        if (($data['crossOrigin'] ?? false) !== false) {
            throw new WebAuthnException('Cross-origin requests are not accepted.');
        }
    }

    private function checkAuthenticatorData(AuthenticatorData $data): void
    {
        if (!hash_equals(hash('sha256', $this->id, true), $data->rpIdHash)) {
            throw new WebAuthnException('The credential is for another site.');
        }
        if (!$data->userPresent() || !$data->userVerified()) {
            throw new WebAuthnException('The authenticator did not verify the user.');
        }
    }
}
