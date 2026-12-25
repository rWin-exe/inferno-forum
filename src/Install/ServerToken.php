<?php

declare(strict_types=1);

namespace Inferno\Install;

use Inferno\Kernel\Paths;

/**
 * Proof that a visitor can read the server's files. Until the board is
 * installed, and while an update waits to be applied, anyone who reaches the
 * board could press the button; so the installer and the updater ask for a
 * token they write to the storage directory, which only someone with access
 * to the server can read.
 */
final readonly class ServerToken
{
    public const string INSTALL = 'storage/install-token.txt';
    public const string UPGRADE = 'storage/upgrade-token.txt';

    public function __construct(private Paths $paths)
    {
    }

    /** The token in the file, created on first use; null when it cannot be written. */
    public function get(string $file): ?string
    {
        $path = $this->paths->base($file);
        if (is_file($path)) {
            $token = trim((string) file_get_contents($path));
            if (preg_match('/^[A-Z2-9]{4}(-[A-Z2-9]{4}){3}$/', $token) === 1) {
                return $token;
            }
        }
        // 16 characters without look-alikes (no 0/O, 1/I): easy to copy, 80 bits.
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $token = implode('-', array_map(
            static fn (): string => implode('', array_map(static fn (): string => $alphabet[random_int(0, 31)], range(1, 4))),
            range(1, 4),
        ));
        if (@file_put_contents($path, $token . "\n", LOCK_EX) === false) {
            return null;
        }
        @chmod($path, 0o600);
        return $token;
    }

    /** Case and separators do not matter, so the token can be typed as well as pasted. */
    public function matches(string $file, string $input): bool
    {
        $token = $this->get($file);
        $input = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $input) ?? '');
        return $token !== null && $input !== '' && hash_equals(str_replace('-', '', $token), $input);
    }

    public function delete(string $file): void
    {
        @unlink($this->paths->base($file));
    }
}
