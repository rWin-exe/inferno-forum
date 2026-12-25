<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Push\Base64Url;
use Inferno\Push\P256;
use OpenSSLAsymmetricKey;

/**
 * Plays a browser: a push subscription with its own keys, and decryption
 * of what the board sends to it (RFC 8291 and RFC 8188, the receiving side).
 */
final class PushReceiver
{
    public readonly OpenSSLAsymmetricKey $privateKey;
    public readonly string $publicKey;
    public readonly string $authSecret;

    public function __construct(public readonly string $endpoint = 'https://fcm.googleapis.com/fcm/send/test-endpoint-1')
    {
        [$this->privateKey, $this->publicKey] = P256::generate();
        $this->authSecret = random_bytes(16);
    }

    /**
     * What PushSubscription.toJSON() returns in a browser.
     *
     * @return array{endpoint: string, expirationTime: null, keys: array{p256dh: string, auth: string}}
     */
    public function subscription(): array
    {
        return [
            'endpoint' => $this->endpoint,
            'expirationTime' => null,
            'keys' => ['p256dh' => Base64Url::encode($this->publicKey), 'auth' => Base64Url::encode($this->authSecret)],
        ];
    }

    public function decrypt(string $body): string
    {
        return BoardDirectory::strip(self::open($body, $this->privateKey, $this->publicKey, $this->authSecret));
    }

    public static function open(string $body, OpenSSLAsymmetricKey $privateKey, string $publicKey, string $authSecret): string
    {
        $salt = substr($body, 0, 16);
        $recordSize = unpack('N', substr($body, 16, 4))[1] ?? 0;
        $idLength = ord($body[20]);
        $senderKey = substr($body, 21, $idLength);
        $record = substr($body, 21 + $idLength);
        if ($recordSize < 18 || strlen($record) > $recordSize) {
            throw new \RuntimeException('Not a single aes128gcm record.');
        }
        $ikm = hash_hkdf('sha256', P256::sharedSecret($privateKey, $senderKey), 32, "WebPush: info\0" . $publicKey . $senderKey, $authSecret);
        $key = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $plaintext = openssl_decrypt(substr($record, 0, -16), 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, substr($record, -16));
        if ($plaintext === false) {
            throw new \RuntimeException('Decryption failed.');
        }
        // The last record ends with the 0x02 delimiter, possibly followed by zero padding.
        $plaintext = rtrim($plaintext, "\0");
        if (!str_ends_with($plaintext, "\x02")) {
            throw new \RuntimeException('Missing last-record delimiter.');
        }
        return substr($plaintext, 0, -1);
    }
}
