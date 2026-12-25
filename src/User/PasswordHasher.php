<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Kernel\Attribute\FromConfig;
use SensitiveParameter;

/**
 * Argon2id password hashing with transparent re-hashing when parameters
 * change.
 */
final readonly class PasswordHasher
{
    /** @var array{memory_cost: int, time_cost: int, threads: int} */
    private array $options;

    public function __construct(
        #[FromConfig('security.password.memory_cost')] int $memoryCost = 65536,
        #[FromConfig('security.password.time_cost')] int $timeCost = 3,
        #[FromConfig('security.password.threads')] int $threads = 1,
    ) {
        $this->options = ['memory_cost' => $memoryCost, 'time_cost' => $timeCost, 'threads' => $threads];
    }

    public function hash(#[SensitiveParameter] string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, $this->options);
    }

    public function verify(#[SensitiveParameter] string $password, string $hash): bool
    {
        if ($hash === '') {
            return false;
        }
        // Passwords set on a forum this board was imported from (needsRehash() replaces them).
        if (LegacyPasswords::handles($hash)) {
            return LegacyPasswords::verify($password, $hash);
        }
        // An imported bcrypt or Argon2 hash asking for absurd work is refused rather than computed.
        return LegacyPasswords::reasonable($hash) && password_verify($password, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID, $this->options);
    }
}
