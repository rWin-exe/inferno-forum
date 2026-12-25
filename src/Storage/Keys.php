<?php

declare(strict_types=1);

namespace Inferno\Storage;

use InvalidArgumentException;

/**
 * The names files are stored under. Only names the board makes itself are
 * accepted: letters, digits, dots, dashes and underscores, in parts joined
 * by single slashes, none of them "." or "..". Such a name means the same
 * on every file system and in every bucket, and can never leave the
 * store's directory or prefix.
 */
final class Keys
{
    public const int MAX_LENGTH = 512;

    /** @throws InvalidArgumentException for any other name */
    public static function check(string $key): string
    {
        if ($key === '' || strlen($key) > self::MAX_LENGTH || preg_match('~^[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$~D', $key) !== 1) {
            throw new InvalidArgumentException('Invalid storage key.');
        }
        foreach (explode('/', $key) as $part) {
            if ($part === '.' || $part === '..') {
                throw new InvalidArgumentException('Invalid storage key.');
            }
        }
        return $key;
    }

    public static function valid(string $key): bool
    {
        try {
            self::check($key);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
