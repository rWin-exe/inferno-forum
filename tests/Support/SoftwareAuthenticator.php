<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use OpenSSLAsymmetricKey;

/**
 * A minimal WebAuthn authenticator for tests: it creates an ES256 passkey
 * and signs sign-in requests, producing exactly the JSON a browser sends.
 * Overrides let tests break one thing at a time.
 */
final class SoftwareAuthenticator
{
    public const int USER_PRESENT = 0x01;
    public const int USER_VERIFIED = 0x04;
    public const int ATTESTED = 0x40;

    public readonly string $credentialId;
    public int $counter = 0;
    public string $userHandle = '';
    private readonly OpenSSLAsymmetricKey $key;

    public function __construct(
        private readonly string $rpId = 'localhost',
        private readonly string $origin = 'http://localhost',
    ) {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) {
            throw new \RuntimeException('Could not create a test key.');
        }
        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    /**
     * @param array<string, mixed> $options from the board (the "publicKey" member)
     * @param array{origin?: string, rpId?: string, flags?: int, challenge?: string, type?: string} $overrides
     * @return array<string, mixed>
     */
    public function create(array $options, array $overrides = []): array
    {
        $this->userHandle = (string) $options['user']['id'];
        $clientData = $this->clientData($overrides['type'] ?? 'webauthn.create', $overrides['challenge'] ?? (string) $options['challenge'], $overrides);
        $ec = openssl_pkey_get_details($this->key)['ec'] ?? [];
        $cose = self::cbor([1 => 2, 3 => -7, -1 => 1, -2 => new CborBytes(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)), -3 => new CborBytes(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))]);
        $authData = hash('sha256', $overrides['rpId'] ?? $this->rpId, true)
            . chr($overrides['flags'] ?? (self::USER_PRESENT | self::USER_VERIFIED | self::ATTESTED))
            . pack('N', $this->counter)
            . str_repeat("\0", 16)
            . pack('n', strlen($this->credentialId)) . $this->credentialId
            . $cose;
        $attestation = self::cbor(['fmt' => 'none', 'attStmt' => [], 'authData' => new CborBytes($authData)]);
        return [
            'id' => self::b64($this->credentialId),
            'rawId' => self::b64($this->credentialId),
            'type' => 'public-key',
            'response' => ['clientDataJSON' => self::b64($clientData), 'attestationObject' => self::b64($attestation), 'transports' => ['internal', 'bogus']],
        ];
    }

    /**
     * @param array<string, mixed> $options from the board (the "publicKey" member)
     * @param array{origin?: string, rpId?: string, flags?: int, challenge?: string, type?: string, counter?: int, userHandle?: string, tamper?: bool} $overrides
     * @return array<string, mixed>
     */
    public function get(array $options, array $overrides = []): array
    {
        // An overridden counter applies to this response only.
        $counter = $overrides['counter'] ?? ++$this->counter;
        $clientData = $this->clientData($overrides['type'] ?? 'webauthn.get', $overrides['challenge'] ?? (string) $options['challenge'], $overrides);
        $authData = hash('sha256', $overrides['rpId'] ?? $this->rpId, true)
            . chr($overrides['flags'] ?? (self::USER_PRESENT | self::USER_VERIFIED))
            . pack('N', $counter);
        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);
        if ($overrides['tamper'] ?? false) {
            $authData[0] = $authData[0] === 'a' ? 'b' : 'a';
        }
        return [
            'id' => self::b64($this->credentialId),
            'rawId' => self::b64($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::b64($clientData),
                'authenticatorData' => self::b64($authData),
                'signature' => self::b64((string) $signature),
                'userHandle' => $overrides['userHandle'] ?? $this->userHandle,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function clientData(string $type, string $challenge, array $overrides): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $overrides['origin'] ?? $this->origin, 'crossOrigin' => false], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Encodes maps (PHP arrays), integers, text (strings) and byte strings. */
    public static function cbor(mixed $value): string
    {
        return match (true) {
            is_int($value) && $value >= 0 => self::head(0, $value),
            is_int($value) => self::head(1, -1 - $value),
            $value instanceof CborBytes => self::head(2, strlen($value->bytes)) . $value->bytes,
            is_string($value) => self::head(3, strlen($value)) . $value,
            is_array($value) => self::head(5, count($value)) . implode('', array_map(
                static fn (int|string $k, mixed $v): string => self::cbor($k) . self::cbor($v),
                array_keys($value),
                $value,
            )),
            default => throw new \InvalidArgumentException('Unsupported CBOR value.'),
        };
    }

    private static function head(int $major, int $argument): string
    {
        return match (true) {
            $argument < 24 => chr(($major << 5) | $argument),
            $argument < 0x100 => chr(($major << 5) | 24) . chr($argument),
            $argument < 0x10000 => chr(($major << 5) | 25) . pack('n', $argument),
            default => chr(($major << 5) | 26) . pack('N', $argument),
        };
    }
}
