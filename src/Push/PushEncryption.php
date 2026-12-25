<?php

declare(strict_types=1);

namespace Inferno\Push;

use Inferno\Support\Bytes;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Message encryption for Web Push (RFC 8291) in the aes128gcm content
 * coding (RFC 8188): only the browser that subscribed can read a message,
 * not the push service that carries it.
 */
final class PushEncryption
{
    public const int RECORD_SIZE = 4096;
    /** 86 header bytes and the delimiter and tag of the single record fit in 4096 bytes. */
    public const int MAX_PLAINTEXT = 4096 - 86 - 1 - 16;

    /**
     * @param string $userAgentPublicKey the subscription's p256dh key (65 bytes)
     * @param string $authSecret the subscription's auth secret (16 bytes)
     * @param array{0: OpenSSLAsymmetricKey, 1: string}|null $serverKeys a one-time key pair; fresh unless given (tests)
     * @param string|null $salt 16 random bytes unless given (tests)
     */
    public static function encrypt(string $plaintext, string $userAgentPublicKey, string $authSecret, ?array $serverKeys = null, ?string $salt = null): string
    {
        if (strlen($plaintext) > self::MAX_PLAINTEXT) {
            throw new RuntimeException('The push message is too long.');
        }
        if (strlen($authSecret) !== 16) {
            throw new RuntimeException('The auth secret must have 16 bytes.');
        }
        [$serverKey, $serverPublicKey] = $serverKeys ?? P256::generate();
        $salt ??= random_bytes(16);

        $ecdhSecret = P256::sharedSecret($serverKey, $userAgentPublicKey);
        $ikm = hash_hkdf('sha256', $ecdhSecret, 32, "WebPush: info\0" . $userAgentPublicKey . $serverPublicKey, $authSecret);
        $contentKey = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        // One record: the message, then the delimiter of the last record (0x02).
        $ciphertext = openssl_encrypt($plaintext . "\x02", 'aes-128-gcm', $contentKey, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('Encryption failed.');
        }
        return $salt . pack('N', self::RECORD_SIZE) . Bytes::byte(strlen($serverPublicKey)) . $serverPublicKey . $ciphertext . $tag;
    }
}
