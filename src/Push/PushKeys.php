<?php

declare(strict_types=1);

namespace Inferno\Push;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Security\Keyring;
use Inferno\Support\Logger;
use OpenSSLAsymmetricKey;

/**
 * The board's VAPID key pair (RFC 8292), which identifies it to push
 * services. Created on first use and stored encrypted with the installation
 * secret. Browsers bind every subscription to the public key, so if the
 * private key can no longer be read (app.key was replaced), a new pair is
 * made and the old subscriptions, which cannot work any more, are removed.
 */
final class PushKeys
{
    private ?OpenSSLAsymmetricKey $privateKey = null;
    private string $publicKey = '';

    public function __construct(
        private readonly Connection $db,
        private readonly Keyring $keyring,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /** The public key as browsers expect it (base64url of the 65-byte point). */
    public function applicationServerKey(): string
    {
        $this->load();
        return Base64Url::encode($this->publicKey);
    }

    public function publicKey(): string
    {
        $this->load();
        return $this->publicKey;
    }

    public function privateKey(): OpenSSLAsymmetricKey
    {
        $this->load();
        return $this->privateKey ?? throw new \LogicException('Push keys are not loaded.');
    }

    private function load(): void
    {
        if ($this->privateKey !== null) {
            return;
        }
        $row = $this->db->first('SELECT public_key, private_key FROM push_keys WHERE id = 1');
        if ($row === null) {
            [$key, $point] = P256::generate();
            if (!openssl_pkey_export($key, $pem) || !is_string($pem)) {
                throw new \RuntimeException('The push key could not be exported.');
            }
            // Two requests may race to create the pair; the first one stored wins.
            $this->db->insertIgnore('push_keys', [
                'id' => 1,
                'public_key' => Base64Url::encode($point),
                'private_key' => $this->keyring->encrypt('push', $pem),
                'created_at' => $this->clock->timestamp(),
            ], ['id']);
            $row = $this->db->first('SELECT public_key, private_key FROM push_keys WHERE id = 1') ?? throw new \RuntimeException('Push keys vanished.');
        }
        $pem = $this->keyring->decrypt('push', (string) $row['private_key']);
        $key = $pem === null ? false : openssl_pkey_get_private($pem);
        if ($key === false) {
            $this->logger->warning('The push key could not be decrypted (was app.key replaced?). Creating a new one; existing push subscriptions are removed.');
            $this->db->transaction(static function (Connection $db): void {
                $db->execute('DELETE FROM push_keys');
                $db->execute('DELETE FROM push_subscriptions');
            });
            $this->load();
            return;
        }
        $this->privateKey = $key;
        $this->publicKey = Base64Url::decode((string) $row['public_key']) ?? '';
    }
}
