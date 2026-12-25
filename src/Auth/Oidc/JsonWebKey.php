<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

use Inferno\Support\Bytes;

/**
 * A public key from a provider's key set (JWK, RFC 7517 and 8037), in a
 * form OpenSSL or libsodium can check signatures with. RSA keys need at
 * least 2048 bits; EC keys use P-256, P-384 or P-521; OKP keys Ed25519.
 * Keys that are not for signatures, and other kinds of keys, are skipped.
 */
final readonly class JsonWebKey
{
    private const array CURVES = [
        // Curve => [OID (DER), coordinate size in bytes, algorithm]
        'P-256' => ['06082a8648ce3d030107', 32, 'ES256'],
        'P-384' => ['06052b81040022', 48, 'ES384'],
        'P-521' => ['06052b81040023', 66, 'ES512'],
    ];

    private function __construct(
        public string $kid,
        /** RSA, EC or OKP. */
        public string $type,
        /** P-256, P-384, P-521 or Ed25519; empty for RSA keys. */
        public string $curve,
        /** The algorithm the key is limited to, if the provider says so. */
        public string $alg,
        /** PEM for RSA and EC keys, the raw public key for Ed25519. */
        private string $key,
    ) {
    }

    /**
     * The usable keys of a key set (a decoded jwks_uri document).
     *
     * @return list<self>
     */
    public static function set(mixed $document): array
    {
        $keys = is_array($document) && is_array($document['keys'] ?? null) ? $document['keys'] : [];
        $usable = [];
        foreach ($keys as $jwk) {
            $key = is_array($jwk) ? self::fromArray($jwk) : null;
            if ($key !== null) {
                $usable[] = $key;
            }
        }
        return $usable;
    }

    /**
     * @param array<mixed> $jwk
     */
    public static function fromArray(array $jwk): ?self
    {
        if (($jwk['use'] ?? 'sig') !== 'sig') {
            return null;
        }
        if (array_key_exists('key_ops', $jwk) && (!is_array($jwk['key_ops']) || !in_array('verify', $jwk['key_ops'], true))) {
            return null;
        }
        $kid = is_string($jwk['kid'] ?? null) ? $jwk['kid'] : '';
        $alg = is_string($jwk['alg'] ?? null) ? $jwk['alg'] : '';
        return match ($jwk['kty'] ?? null) {
            'RSA' => self::rsa($jwk, $kid, $alg),
            'EC' => self::ec($jwk, $kid, $alg),
            'OKP' => self::okp($jwk, $kid, $alg),
            default => null,
        };
    }

    /** Whether this key can check signatures made with $alg. */
    public function supports(string $alg): bool
    {
        if ($this->alg !== '' && $this->alg !== $alg) {
            return false;
        }
        return match ($alg) {
            'RS256', 'RS384', 'RS512' => $this->type === 'RSA',
            'ES256', 'ES384', 'ES512' => $this->type === 'EC' && self::CURVES[$this->curve][2] === $alg,
            'EdDSA' => $this->curve === 'Ed25519',
            default => false,
        };
    }

    public function verify(string $alg, string $data, string $signature): bool
    {
        if (!$this->supports($alg)) {
            return false;
        }
        if ($alg === 'EdDSA') {
            return strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES && $this->key !== '' && sodium_crypto_sign_verify_detached($signature, $data, $this->key);
        }
        if ($this->type === 'EC') {
            // JWS carries r‖s; OpenSSL wants the DER sequence of both.
            $size = self::CURVES[$this->curve][1];
            if (strlen($signature) !== 2 * $size) {
                return false;
            }
            $signature = self::der(0x30, self::integer(substr($signature, 0, $size)) . self::integer(substr($signature, $size)));
        }
        $digest = match (substr($alg, 2)) {
            '256' => OPENSSL_ALGO_SHA256,
            '384' => OPENSSL_ALGO_SHA384,
            default => OPENSSL_ALGO_SHA512,
        };
        $key = openssl_pkey_get_public($this->key);
        return $key !== false && openssl_verify($data, $signature, $key, $digest) === 1;
    }

    /**
     * @param array<mixed> $jwk
     */
    private static function rsa(array $jwk, string $kid, string $alg): ?self
    {
        $n = ltrim(self::bytes($jwk['n'] ?? null), "\x00");
        $e = ltrim(self::bytes($jwk['e'] ?? null), "\x00");
        if (strlen($n) < 256 || $e === '' || strlen($e) > 8) {
            return null; // below 2048 bits, or not a key at all
        }
        $rsaKey = self::der(0x30, self::integer($n) . self::integer($e));
        $algorithm = self::der(0x30, (string) hex2bin('06092a864886f70d010101') . "\x05\x00");
        return new self($kid, 'RSA', '', $alg, self::pem(self::der(0x30, $algorithm . self::der(0x03, "\x00" . $rsaKey))));
    }

    /**
     * @param array<mixed> $jwk
     */
    private static function ec(array $jwk, string $kid, string $alg): ?self
    {
        $curve = $jwk['crv'] ?? null;
        if (!is_string($curve) || !isset(self::CURVES[$curve])) {
            return null;
        }
        [$oid, $size] = self::CURVES[$curve];
        $x = self::bytes($jwk['x'] ?? null);
        $y = self::bytes($jwk['y'] ?? null);
        if (strlen($x) !== $size || strlen($y) !== $size) {
            return null;
        }
        $algorithm = self::der(0x30, (string) hex2bin('06072a8648ce3d0201' . $oid));
        $pem = self::pem(self::der(0x30, $algorithm . self::der(0x03, "\x00\x04" . $x . $y)));
        // OpenSSL refuses points that are not on the curve.
        return openssl_pkey_get_public($pem) !== false ? new self($kid, 'EC', $curve, $alg, $pem) : null;
    }

    /**
     * @param array<mixed> $jwk
     */
    private static function okp(array $jwk, string $kid, string $alg): ?self
    {
        $x = self::bytes($jwk['x'] ?? null);
        if (($jwk['crv'] ?? null) !== 'Ed25519' || strlen($x) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return null;
        }
        return new self($kid, 'OKP', 'Ed25519', $alg, $x);
    }

    private static function bytes(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return '';
        }
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }

    private static function integer(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '' || (ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes; // keep the integer positive
        }
        return self::der(0x02, $bytes);
    }

    private static function der(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return Bytes::byte($tag) . Bytes::byte($length) . $content;
        }
        $bytes = ltrim(pack('N', $length), "\x00");
        return Bytes::byte($tag) . Bytes::byte(0x80 | strlen($bytes)) . $bytes . $content;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }
}
