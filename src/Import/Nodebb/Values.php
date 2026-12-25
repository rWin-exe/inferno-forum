<?php

declare(strict_types=1);

namespace Inferno\Import\Nodebb;

/**
 * Values as NodeBB stored them, made text the way Redis keeps them: the
 * numbers and booleans MongoDB and PostgreSQL keep as such, and MongoDB's
 * extended JSON ({"$numberLong": "…"}, {"$date": …}).
 */
final class Values
{
    /**
     * @param array<mixed> $fields
     * @return array<string, string>
     */
    public static function fields(array $fields): array
    {
        $text = [];
        foreach ($fields as $name => $value) {
            $text[(string) $name] = self::text($value);
        }
        return $text;
    }

    public static function text(mixed $value): string
    {
        $value = self::scalar($value);
        return match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value) && $value === floor($value) && abs($value) < 1e18 ? (string) (int) $value : (string) $value,
            $value === null => '',
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
        };
    }

    /**
     * MongoDB's extended JSON as the plain value it stands for ({"$numberLong": "5"} is 5, a date is
     * its milliseconds since 1970); anything else as it is.
     */
    public static function scalar(mixed $value): mixed
    {
        if (!is_array($value) || count($value) !== 1) {
            return $value;
        }
        $type = array_key_first($value);
        $inner = $value[$type];
        return match ($type) {
            '$numberLong', '$numberInt' => is_numeric($inner) ? (int) $inner : $value,
            '$numberDouble', '$numberDecimal' => is_numeric($inner) ? (float) $inner : $value,
            '$oid', '$symbol' => is_string($inner) ? $inner : $value,
            '$date' => self::date($inner) ?? $value,
            default => $value,
        };
    }

    /** Text that is a whole number ("12"), as NodeBB's ids are; null for anything else ("remote:…"). */
    public static function id(string $value): ?int
    {
        return preg_match('/^[1-9][0-9]{0,17}$/', $value) === 1 ? (int) $value : null;
    }

    /** NodeBB's times are milliseconds since 1970: seconds, as the board keeps them. */
    public static function seconds(string $milliseconds): int
    {
        return is_numeric($milliseconds) ? max(0, intdiv((int) (float) $milliseconds, 1000)) : 0;
    }

    private static function date(mixed $date): ?int
    {
        $date = self::scalar($date);
        if (is_int($date) || is_float($date)) {
            return (int) $date;
        }
        if (!is_string($date)) {
            return null;
        }
        try {
            return (int) new \DateTimeImmutable($date)->format('Uv');
        } catch (\Exception) {
            return null;
        }
    }
}
