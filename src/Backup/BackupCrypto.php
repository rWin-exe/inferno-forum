<?php

declare(strict_types=1);

namespace Inferno\Backup;

use RuntimeException;

/**
 * Encrypts a backup with a passphrase, and decrypts it again: Argon2id turns
 * the passphrase into a key, and XChaCha20-Poly1305 (libsodium's secret
 * stream) encrypts the file in authenticated chunks, so that a wrong
 * passphrase, a changed byte or a cut-off file is noticed.
 *
 * Layout: the magic bytes, the Argon2id salt and costs, the stream header,
 * then chunks, each with its length in front.
 */
final class BackupCrypto
{
    public const string MAGIC = "INFERNO-BACKUP-ENC\x01";
    private const int CHUNK = 1 << 16;

    /** Whether a file starts like an encrypted backup. */
    public static function isEncrypted(string $path): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $start = fread($handle, strlen(self::MAGIC));
        fclose($handle);
        return $start === self::MAGIC;
    }

    public static function encrypt(string $source, string $target, string $passphrase): void
    {
        self::requireSodium();
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE;
        $memory = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE;
        $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $passphrase, $salt, $ops, $memory, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        sodium_memzero($key);
        if (!is_string($state) || !is_string($header)) {
            throw new RuntimeException('The encryption could not start.');
        }

        $in = self::open($source, 'rb');
        $out = self::open($target, 'wb');
        try {
            fwrite($out, self::MAGIC . $salt . pack('NN', $ops, $memory) . $header);
            $size = filesize($source) ?: 0;
            $done = 0;
            do {
                $chunk = fread($in, self::CHUNK);
                $chunk = $chunk === false ? '' : $chunk;
                $done += strlen($chunk);
                $tag = $done >= $size ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                $sealed = sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, '', $tag);
                fwrite($out, pack('N', strlen($sealed)) . $sealed);
            } while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * @throws RuntimeException when the passphrase is wrong or the file damaged
     */
    public static function decrypt(string $source, string $target, string $passphrase): void
    {
        self::requireSodium();
        $in = self::open($source, 'rb');
        $out = self::open($target, 'wb');
        try {
            $magic = fread($in, strlen(self::MAGIC));
            $salt = fread($in, SODIUM_CRYPTO_PWHASH_SALTBYTES);
            $costs = fread($in, 8);
            $header = fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            if ($magic !== self::MAGIC || !is_string($salt) || !is_string($costs) || strlen($costs) !== 8 || !is_string($header)) {
                throw new RuntimeException('This is not an encrypted backup of Inferno Forum.');
            }
            $limits = unpack('Nops/Nmemory', $costs);
            if ($limits === false || !is_int($limits['ops']) || !is_int($limits['memory'])) {
                throw new RuntimeException('This is not an encrypted backup of Inferno Forum.');
            }
            $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $passphrase, $salt, $limits['ops'], $limits['memory'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            sodium_memzero($key);
            $final = false;
            while (!$final) {
                $length = fread($in, 4);
                $unpacked = is_string($length) && strlen($length) === 4 ? unpack('Nlength', $length) : false;
                if ($unpacked === false || !is_int($unpacked['length']) || $unpacked['length'] > self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                    throw new RuntimeException('The backup is cut off or damaged.');
                }
                $sealed = $unpacked['length'] > 0 ? fread($in, $unpacked['length']) : '';
                $opened = is_string($sealed) ? sodium_crypto_secretstream_xchacha20poly1305_pull($state, $sealed) : false;
                if ($opened === false) {
                    throw new RuntimeException('The passphrase is wrong, or the backup is damaged.');
                }
                [$chunk, $tag] = $opened;
                if (!is_string($chunk)) {
                    throw new RuntimeException('The passphrase is wrong, or the backup is damaged.');
                }
                fwrite($out, $chunk);
                $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    private static function requireSodium(): void
    {
        if (!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new RuntimeException('Encrypted backups need PHP\'s sodium extension.');
        }
    }

    /**
     * @return resource
     */
    private static function open(string $path, string $mode): mixed
    {
        $handle = fopen($path, $mode);
        if ($handle === false) {
            throw new RuntimeException("{$path} cannot be opened.");
        }
        return $handle;
    }
}
