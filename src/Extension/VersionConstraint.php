<?php

declare(strict_types=1);

namespace Inferno\Extension;

/**
 * Version requirements as extensions state them: comparisons separated by
 * spaces, all of which must hold (">=1.0 <2.0"), "^1.2" for 1.2 or later
 * before 2.0, or an exact version ("1.4.0").
 */
final class VersionConstraint
{
    private const string VERSION = '\d+(?:\.\d+){0,2}(?:-[0-9A-Za-z.]+)?';

    public static function isValid(string $constraint): bool
    {
        $parts = self::parts($constraint);
        return $parts !== [] && array_all($parts, static fn (string $part): bool => preg_match('/^(?:\^|>=|<=|>|<|==|=|!=)?' . self::VERSION . '$/', $part) === 1);
    }

    public static function satisfies(string $version, string $constraint): bool
    {
        if (!self::isValid($constraint) || preg_match('/^' . self::VERSION . '$/', $version) !== 1) {
            return false;
        }
        $version = self::normalize($version);
        foreach (self::parts($constraint) as $part) {
            if (preg_match('/^(\^|>=|<=|>|<|==|=|!=)?(.+)$/', $part, $m) !== 1) {
                return false;
            }
            $operator = $m[1] !== '' ? $m[1] : '==';
            $target = self::normalize($m[2]);
            if ($operator === '^') {
                if (!version_compare($version, $target, '>=') || !version_compare($version, self::nextBreaking($target), '<')) {
                    return false;
                }
            } elseif (!version_compare($version, $target, $operator === '=' ? '==' : $operator)) {
                return false;
            }
        }
        return true;
    }

    /** -1, 0 or 1 as $a is older than, the same as or newer than $b ("1.2" is "1.2.0"). */
    public static function compare(string $a, string $b): int
    {
        return version_compare(self::normalize($a), self::normalize($b));
    }

    /** @return list<string> */
    private static function parts(string $constraint): array
    {
        return array_values(array_filter(preg_split('/\s+/', trim($constraint)) ?: [], static fn (string $part): bool => $part !== ''));
    }

    /** "8.6" as "8.6.0", so that it compares as the release it names. */
    private static function normalize(string $version): string
    {
        $parts = explode('-', $version, 2);
        $suffix = $parts[1] ?? null;
        $numbers = array_pad(explode('.', $parts[0]), 3, '0');
        return implode('.', $numbers) . ($suffix !== null ? '-' . $suffix : '');
    }

    /** The first version "^" no longer allows: the next major one, or the next minor one before 1.0. */
    private static function nextBreaking(string $version): string
    {
        [$major, $minor] = array_map(intval(...), explode('.', explode('-', $version)[0]));
        return $major > 0 ? ($major + 1) . '.0.0' : '0.' . ($minor + 1) . '.0';
    }
}
