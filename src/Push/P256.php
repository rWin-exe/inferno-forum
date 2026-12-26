<?php

declare(strict_types=1);

namespace Inferno\Push;

use Inferno\Support\Bytes;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * The NIST P-256 operations Web Push needs, on top of OpenSSL: keys from and
 * to the uncompressed point form browsers use (65 bytes starting with 0x04),
 * ECDH, and ECDSA signatures in the fixed-length form JOSE expects.
 */
final class P256
{
    public const int POINT_LENGTH = 65;
    /** SubjectPublicKeyInfo header for id-ecPublicKey / prime256v1, followed by the point. */
    private const string SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';
    /** PHP makes and exports keys only with a settings file, and may not find the system's: on Windows there usually is none. */
    private const string SETTINGS = __DIR__ . '/openssl.cnf';

    /**
     * A fresh key pair.
     *
     * @return array{0: OpenSSLAsymmetricKey, 1: string} the private key and its public point
     */
    public static function generate(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => self::SETTINGS]);
        if ($key === false) {
            throw new RuntimeException('OpenSSL could not create a P-256 key.');
        }
        return [$key, self::point($key)];
    }

    /** A private key as PEM, not encrypted. */
    public static function export(OpenSSLAsymmetricKey $key): string
    {
        if (!openssl_pkey_export($key, $pem, null, ['config' => self::SETTINGS]) || !is_string($pem)) {
            throw new RuntimeException('OpenSSL could not export the key.');
        }
        return $pem;
    }

    /** The uncompressed public point of a key. */
    public static function point(OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);
        $ec = is_array($details) ? ($details['ec'] ?? null) : null;
        if (!is_array($ec) || ($ec['curve_name'] ?? '') !== 'prime256v1' || !is_string($ec['x'] ?? null) || !is_string($ec['y'] ?? null)) {
            throw new RuntimeException('Not a P-256 key.');
        }
        return "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    /** A public key from its point; null unless the point is on the curve. */
    public static function publicKey(string $point): ?OpenSSLAsymmetricKey
    {
        if (strlen($point) !== self::POINT_LENGTH || $point[0] !== "\x04") {
            return null;
        }
        $key = openssl_pkey_get_public(self::pem('PUBLIC KEY', hex2bin(self::SPKI_PREFIX) . $point));
        return $key === false ? null : $key;
    }

    /** A private key from its 32-byte scalar and public point (SEC 1 ECPrivateKey). */
    public static function privateKey(string $scalar, string $point): OpenSSLAsymmetricKey
    {
        if (strlen($scalar) !== 32 || strlen($point) !== self::POINT_LENGTH) {
            throw new RuntimeException('Invalid P-256 private key.');
        }
        $der = "\x30\x77\x02\x01\x01\x04\x20" . $scalar
            . "\xa0\x0a\x06\x08" . hex2bin('2a8648ce3d030107')
            . "\xa1\x44\x03\x42\x00" . $point;
        $key = openssl_pkey_get_private(self::pem('EC PRIVATE KEY', $der));
        if ($key === false) {
            throw new RuntimeException('Invalid P-256 private key.');
        }
        return $key;
    }

    /** ECDH: the 32-byte shared secret with the holder of $peerPoint. */
    public static function sharedSecret(OpenSSLAsymmetricKey $privateKey, string $peerPoint): string
    {
        $peer = self::publicKey($peerPoint) ?? throw new RuntimeException('The peer key is not a P-256 point.');
        $secret = openssl_pkey_derive($peer, $privateKey);
        if ($secret === false || strlen($secret) !== 32) {
            throw new RuntimeException('ECDH failed.');
        }
        return $secret;
    }

    /** ECDSA with SHA-256, as r‖s (64 bytes), the form JWS uses for ES256 (RFC 7518, section 3.4). */
    public static function sign(string $data, OpenSSLAsymmetricKey $privateKey): string
    {
        if (!openssl_sign($data, $der, $privateKey, OPENSSL_ALGO_SHA256) || !is_string($der)) {
            throw new RuntimeException('Signing failed.');
        }
        return self::derToRaw($der);
    }

    /** Converts a DER ECDSA signature (SEQUENCE of two INTEGERs) to r‖s. */
    public static function derToRaw(string $der): string
    {
        $offset = 0;
        if (self::byte($der, $offset++) !== 0x30) {
            throw new RuntimeException('Not a DER signature.');
        }
        self::length($der, $offset);
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            if (self::byte($der, $offset++) !== 0x02) {
                throw new RuntimeException('Not a DER signature.');
            }
            $length = self::length($der, $offset);
            $integer = ltrim(substr($der, $offset, $length), "\0");
            $offset += $length;
            if (strlen($integer) > 32) {
                throw new RuntimeException('Signature value too long.');
            }
            $raw .= str_pad($integer, 32, "\0", STR_PAD_LEFT);
        }
        return $raw;
    }

    /** Converts r‖s back to DER, for verifying with OpenSSL. */
    public static function rawToDer(string $raw): string
    {
        if (strlen($raw) !== 64) {
            throw new RuntimeException('An ES256 signature has 64 bytes.');
        }
        $integers = '';
        foreach (str_split($raw, 32) as $part) {
            $part = ltrim($part, "\0");
            if ($part === '' || ord($part[0]) >= 0x80) {
                $part = "\0" . $part;
            }
            $integers .= "\x02" . Bytes::byte(strlen($part)) . $part;
        }
        return "\x30" . Bytes::byte(strlen($integers)) . $integers;
    }

    private static function pem(string $label, string $der): string
    {
        return "-----BEGIN {$label}-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END {$label}-----\n";
    }

    private static function byte(string $der, int $offset): int
    {
        if ($offset >= strlen($der)) {
            throw new RuntimeException('Truncated DER.');
        }
        return ord($der[$offset]);
    }

    private static function length(string $der, int &$offset): int
    {
        $length = self::byte($der, $offset++);
        if ($length === 0x81) {
            $length = self::byte($der, $offset++);
        } elseif ($length > 0x80) {
            throw new RuntimeException('Unsupported DER length.');
        }
        return $length;
    }
}
