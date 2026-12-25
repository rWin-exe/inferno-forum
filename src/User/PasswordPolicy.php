<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Support\Str;
use SensitiveParameter;

/**
 * Length-first password policy (NIST SP 800-63B): a minimum length, a
 * blocklist of the most common passwords, and no password derived from
 * the username. No arbitrary composition rules.
 */
final readonly class PasswordPolicy
{
    private const array COMMON = [
        'password', 'password1', 'password12', 'password123', 'password1234', '123456789', '1234567890', '12345678910',
        'qwertyuiop', 'qwerty123', 'qwerty1234', '1q2w3e4r5t', '1qaz2wsx3edc', 'iloveyou', 'iloveyou1', 'sunshine1',
        'princess1', 'football1', 'baseball1', 'welcome1', 'welcome123', 'letmein123', 'trustno1', 'superman1',
        'starwars1', 'whatever1', 'dragon123', 'monkey123', 'abc123456', 'abcd12345', 'abcdefgh', 'abcdefghij',
        'administrator', 'admin12345', 'changeme', 'changeme123', 'passw0rd', 'p@ssw0rd', 'p@ssword', 'zaq12wsx',
        'aaaaaaaaaa', '1111111111', '0000000000', 'asdfghjkl', 'asdfghjkl1', 'qazwsxedc', 'michael123', 'jennifer1',
        'computer1', 'internet1', 'forum12345', 'community1', 'inferno123', 'infernoforum',
    ];

    public function __construct(#[FromConfig('security.password.min_length')] public int $minLength = 10)
    {
    }

    /**
     * @return string|null phrase key of the problem, or null when acceptable
     */
    public function check(#[SensitiveParameter] string $password, string $username = ''): ?string
    {
        if (Str::length($password) < $this->minLength) {
            return 'auth.password_too_short';
        }
        $lower = mb_strtolower($password);
        if (in_array($lower, self::COMMON, true) || count(array_unique(mb_str_split($lower))) < 4) {
            return 'auth.password_weak';
        }
        $name = mb_strtolower(trim($username));
        if ($name !== '' && mb_strlen($name) >= 3 && str_contains($lower, $name)) {
            return 'auth.password_weak';
        }
        return null;
    }
}
