<?php

declare(strict_types=1);

namespace Inferno\Security;

use Inferno\Kernel\Attribute\FromConfig;
use RuntimeException;
use SensitiveParameter;

/**
 * Derives purpose-specific keys from the installation secret (app.key) with
 * libsodium's KDF, so a key is never reused across contexts (CSRF signing,
 * TOTP secret encryption, signed URLs, …).
 */
final class Keyring
{
    /** Purpose => 8-byte KDF context, subkey id. */
    private const array CONTEXTS = [
        'csrf' => ['infcsrf1', 1],
        'totp' => ['inftotp1', 2],
        'url' => ['infurl01', 3],
        'remember' => ['infremb1', 4],
        'ip' => ['infipan1', 5],
        'push' => ['infpush1', 6],
        'webhook' => ['infwhk01', 7],
        'cache' => ['infcach1', 8],
        'image' => ['infimgp1', 9],
        'browser' => ['infbrws1', 10],
        'oidc' => ['infoidc1', 11],
        'video-poster' => ['infvpst1', 12],
        'online-guest' => ['infonln1', 13],
        // Only to tell, in a backup, which key made it (never to encrypt anything).
        'backup' => ['infbkup1', 14],
        'invitation' => ['infinvt1', 15],
        'link-card' => ['inflkcd1', 16],
        'cron' => ['infcron1', 17],
    ];

    private readonly string $master;
    /** @var array<string, string> */
    private array $derived = [];

    public function __construct(#[FromConfig('app.key'), SensitiveParameter] string $key)
    {
        $raw = base64_decode($key, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_KDF_KEYBYTES) {
            throw new RuntimeException('app.key must be 32 random bytes, base64-encoded. Run the installer or `bin/inferno key:generate`.');
        }
        $this->master = $raw;
    }

    public static function generate(): string
    {
        return base64_encode(sodium_crypto_kdf_keygen());
    }

    public function key(string $purpose): string
    {
        if (!isset(self::CONTEXTS[$purpose])) {
            throw new RuntimeException("Unknown key purpose '{$purpose}'.");
        }
        [$context, $id] = self::CONTEXTS[$purpose];
        return $this->derived[$purpose] ??= sodium_crypto_kdf_derive_from_key(32, $id, $context, $this->master);
    }

    /** Keyed BLAKE2b MAC (binary, 32 bytes). */
    public function mac(string $purpose, string $message): string
    {
        return sodium_crypto_generichash($message, $this->key($purpose), 32);
    }

    /** Authenticated encryption (XChaCha20-Poly1305); returns base64url(nonce|ciphertext). */
    public function encrypt(string $purpose, #[SensitiveParameter] string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $purpose, $nonce, $this->key($purpose));
        return sodium_bin2base64($nonce . $ciphertext, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public function decrypt(string $purpose, string $payload): ?string
    {
        try {
            $raw = sodium_base642bin($payload, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            return null;
        }
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (strlen($raw) <= $nonceLength) {
            return null;
        }
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($raw, $nonceLength),
            $purpose,
            substr($raw, 0, $nonceLength),
            $this->key($purpose),
        );
        return $plaintext === false ? null : $plaintext;
    }
}
