<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use OpenSSLAsymmetricKey;
use RuntimeException;

/** Key pairs for tests, also where PHP finds no openssl.cnf of the system (as on Windows). */
final class Keys
{
    public static function rsa(int $bits = 2048): OpenSSLAsymmetricKey
    {
        return self::make(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
    }

    public static function ec(string $curve = 'prime256v1'): OpenSSLAsymmetricKey
    {
        return self::make(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
    }

    /** @param array<string, mixed> $options */
    private static function make(array $options): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new([...$options, 'config' => dirname(__DIR__, 2) . '/src/Push/openssl.cnf']);
        return $key instanceof OpenSSLAsymmetricKey ? $key : throw new RuntimeException('Could not create a test key.');
    }
}
