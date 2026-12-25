<?php

declare(strict_types=1);

namespace Inferno\Support;

/**
 * Reads values whose type is not known in advance: decoded JSON, session
 * and cache entries, configuration, job payloads and other software's
 * data. Each method takes what can sensibly stand for the type and gives
 * the default for anything else, so a malformed value never turns into
 * "Array", 1 or a type error further on.
 */
final class Value
{
    /**
     * Integers; finite floats (cut to a whole number, as PHP does); numeric
     * text such as "42" or "-7"; true and false as 1 and 0.
     */
    public static function int(mixed $value, int $default = 0): int
    {
        return match (true) {
            is_int($value) => $value,
            is_bool($value) => (int) $value,
            is_float($value) => is_finite($value) ? (int) $value : $default,
            is_string($value) && is_numeric($value) => (int) $value,
            default => $default,
        };
    }

    /** Integers and floats as written, and numeric text. */
    public static function float(mixed $value, float $default = 0.0): float
    {
        return match (true) {
            is_float($value) => $value,
            is_int($value) => (float) $value,
            is_string($value) && is_numeric($value) => (float) $value,
            default => $default,
        };
    }

    /** Text as it is; numbers written out; true as "1" and false as "", as PHP writes them. */
    public static function string(mixed $value, string $default = ''): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? '1' : '',
            $value instanceof \Stringable => (string) $value,
            default => $default,
        };
    }

    /** Text that is not empty, or null; for optional settings and claims. */
    public static function nonEmptyString(mixed $value): ?string
    {
        $string = self::string($value);
        return $string === '' ? null : $string;
    }

    /**
     * Booleans; numbers (0 is false); and the words PHP's filter knows:
     * "1", "true", "on", "yes" and "0", "false", "off", "no", "".
     */
    public static function bool(mixed $value, bool $default = false): bool
    {
        return match (true) {
            is_bool($value) => $value,
            is_int($value), is_float($value) => $value != 0,
            is_string($value) => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default,
            default => $default,
        };
    }

    /**
     * @return array<mixed>
     */
    public static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * The entries of an array that have text keys, such as a decoded JSON
     * object.
     *
     * @return array<string, mixed>
     */
    public static function map(mixed $value): array
    {
        $map = [];
        foreach (self::array($value) as $key => $entry) {
            if (is_string($key)) {
                $map[$key] = $entry;
            }
        }
        return $map;
    }

    /**
     * @return list<mixed>
     */
    public static function list(mixed $value): array
    {
        return array_values(self::array($value));
    }

    /**
     * The whole numbers in an array, in order; other entries are left out.
     *
     * @return list<int>
     */
    public static function ints(mixed $value): array
    {
        $ints = [];
        foreach (self::array($value) as $entry) {
            if (is_int($entry) || (is_string($entry) && preg_match('/^-?\d+$/', $entry) === 1)) {
                $ints[] = (int) $entry;
            }
        }
        return $ints;
    }

    /**
     * The text entries of an array, in order, with numbers written out;
     * other entries are left out.
     *
     * @return list<string>
     */
    public static function strings(mixed $value): array
    {
        $strings = [];
        foreach (self::array($value) as $entry) {
            if (is_string($entry) || is_int($entry) || is_float($entry)) {
                $strings[] = (string) $entry;
            }
        }
        return $strings;
    }

    /**
     * Entries with whole-number keys and values, such as id => count from
     * decoded JSON; others are left out.
     *
     * @return array<int, int>
     */
    public static function intMap(mixed $value): array
    {
        $map = [];
        foreach (self::array($value) as $key => $entry) {
            if (is_int($key) && (is_int($entry) || (is_string($entry) && preg_match('/^-?\d+$/', $entry) === 1))) {
                $map[$key] = (int) $entry;
            }
        }
        return $map;
    }

    /**
     * Entries with text keys and whole-number values, such as a route's
     * parameters; others are left out.
     *
     * @return array<string, int>
     */
    public static function namedInts(mixed $value): array
    {
        $map = [];
        foreach (self::array($value) as $key => $entry) {
            if (is_string($key) && (is_int($entry) || (is_string($entry) && preg_match('/^-?\d+$/', $entry) === 1))) {
                $map[$key] = (int) $entry;
            }
        }
        return $map;
    }

    /**
     * Entries with text keys and text (or number) values, such as headers.
     *
     * @return array<string, string>
     */
    public static function stringMap(mixed $value): array
    {
        $map = [];
        foreach (self::array($value) as $key => $entry) {
            if (is_string($key) && (is_string($entry) || is_int($entry) || is_float($entry))) {
                $map[$key] = (string) $entry;
            }
        }
        return $map;
    }
}
