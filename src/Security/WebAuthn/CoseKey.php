<?php

declare(strict_types=1);

namespace Inferno\Security\WebAuthn;

use Inferno\Support\Bytes;

/**
 * A credential public key in COSE form (RFC 9053), limited to the three
 * algorithms authenticators use in practice: ES256 (P-256), RS256 and
 * EdDSA (Ed25519). Verifies assertion signatures.
 */
final readonly class CoseKey
{
    public const int ES256 = -7;
    public const int EDDSA = -8;
    public const int RS256 = -257;

    /** The algorithms offered to authenticators, in order of preference. */
    public const array SUPPORTED = [self::ES256, self::EDDSA, self::RS256];

    private function __construct(
        public int $algorithm,
        /** PEM for ES256 and RS256, the raw 32-byte key for EdDSA. */
        private string $key,
    ) {
    }

    public static function fromCbor(string $cbor): self
    {
        $map = Cbor::decode($cbor);
        if (!is_array($map)) {
            throw new WebAuthnException('The public key is not a COSE map.');
        }
        $type = $map[1] ?? null;
        $algorithm = $map[3] ?? null;

        if ($type === 2 && $algorithm === self::ES256) {
            $x = $map[-2] ?? null;
            $y = $map[-3] ?? null;
            if (($map[-1] ?? null) !== 1 || !is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
                throw new WebAuthnException('Invalid P-256 key.');
            }
            // SubjectPublicKeyInfo for id-ecPublicKey / prime256v1, followed by the uncompressed point.
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
            return new self(self::ES256, self::pem($der));
        }
        if ($type === 3 && $algorithm === self::RS256) {
            $n = $map[-1] ?? null;
            $e = $map[-2] ?? null;
            if (!is_string($n) || !is_string($e) || strlen($n) < 256 || strlen($e) < 1 || strlen($e) > 8) {
                throw new WebAuthnException('Invalid RSA key.');
            }
            $rsaKey = self::der(0x30, self::derInteger($n) . self::derInteger($e));
            $algorithmId = self::der(0x30, hex2bin('06092a864886f70d010101') . "\x05\x00");
            return new self(self::RS256, self::pem(self::der(0x30, $algorithmId . self::der(0x03, "\x00" . $rsaKey))));
        }
        if ($type === 1 && $algorithm === self::EDDSA) {
            $x = $map[-2] ?? null;
            if (($map[-1] ?? null) !== 6 || !is_string($x) || strlen($x) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                throw new WebAuthnException('Invalid Ed25519 key.');
            }
            return new self(self::EDDSA, $x);
        }
        throw new WebAuthnException('Unsupported key type or algorithm.');
    }

    public function verify(string $data, string $signature): bool
    {
        if ($this->algorithm === self::EDDSA) {
            return strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
                && $this->key !== ''
                && sodium_crypto_sign_verify_detached($signature, $data, $this->key);
        }
        $key = openssl_pkey_get_public($this->key);
        // ES256 signatures arrive DER-encoded, which is what OpenSSL expects.
        return $key !== false && openssl_verify($data, $signature, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function derInteger(string $bytes): string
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
}
