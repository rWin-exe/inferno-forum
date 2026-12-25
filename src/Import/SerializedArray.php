<?php

declare(strict_types=1);

namespace Inferno\Import;

/**
 * Arrays that the old forum stored with PHP's serialize(). They are data of
 * somebody else's, so they are read by their lengths and never given to
 * unserialize(), which can create objects.
 */
final class SerializedArray
{
    /** Arrays in arrays beyond this are no data any forum keeps. */
    private const int DEPTH = 16;

    /**
     * The keys and scalar values of a flat array.
     *
     * @return array<array-key, string|int>
     */
    public static function flat(string $serialized): array
    {
        $open = strpos($serialized, '{');
        if (!str_starts_with($serialized, 'a:') || $open === false) {
            return [];
        }
        $tokens = [];
        $pos = $open + 1;
        while (preg_match('/\G(?:s:(\d+):"|i:(-?\d+);|b:([01]);|N;)/', $serialized, $m, 0, $pos) === 1) {
            $pos += strlen($m[0]);
            if (($m[1] ?? '') !== '') {
                $tokens[] = substr($serialized, $pos, (int) $m[1]);
                $pos += (int) $m[1] + 2;
            } elseif (($m[2] ?? '') !== '' || ($m[3] ?? '') !== '') {
                $tokens[] = (int) (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '0'));
            } else {
                $tokens[] = '';
            }
        }
        $values = [];
        foreach (array_chunk($tokens, 2) as $pair) {
            if (count($pair) === 2) {
                $values[$pair[0]] = $pair[1];
            }
        }
        return $values;
    }

    /**
     * An array with all it holds, also further arrays. Of one that is
     * damaged or holds objects nothing is read, as PHP itself would.
     *
     * @return array<array-key, mixed>
     */
    public static function nested(string $serialized): array
    {
        return self::whole($serialized, false);
    }

    /**
     * The same of one whose lengths may count characters instead of bytes:
     * the forum wrote it with one byte for each, and its database has turned
     * it into UTF-8 since.
     *
     * @return array<array-key, mixed>
     */
    public static function recoded(string $serialized): array
    {
        return self::whole($serialized, false) ?: self::whole($serialized, true);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function whole(string $serialized, bool $inCharacters): array
    {
        $value = str_starts_with($serialized, 'a:') ? self::read($serialized, 0, 0, $inCharacters) : null;
        return is_array($value[0] ?? null) ? $value[0] : [];
    }

    /**
     * @return array{mixed, int}|null the value that begins there, and where it ends
     */
    private static function read(string $text, int $at, int $depth, bool $inCharacters): ?array
    {
        $kinds = '/\G(?:i:(-?\d{1,18});|b:([01]);|d:([-+.\dE]{1,40}|INF|-INF|NAN);|(N);|s:(\d{1,10}):"|a:(\d{1,8}):\{)/';
        if ($depth > self::DEPTH || preg_match($kinds, $text, $m, PREG_UNMATCHED_AS_NULL, $at) !== 1) {
            return null;
        }
        $at += strlen($m[0]);
        $scalar = match (true) {
            $m[1] !== null => (int) $m[1],
            $m[2] !== null => $m[2] === '1',
            $m[3] !== null => (float) $m[3],
            default => null,
        };
        if ($m[5] !== null) {
            $length = (int) $m[5];
            if ($inCharacters) {
                // No character has more than four bytes.
                $length = strlen(mb_substr(substr($text, $at, $length * 4), 0, $length, 'UTF-8'));
            }
            return substr($text, $at + $length, 2) === '";' ? [substr($text, $at, $length), $at + $length + 2] : null;
        }
        if ($m[6] === null) {
            return [$scalar, $at];
        }
        $values = [];
        for ($left = (int) $m[6]; $left > 0; $left--) {
            $key = self::read($text, $at, $depth + 1, $inCharacters);
            if ($key === null || !(is_int($key[0]) || is_string($key[0]))) {
                return null;
            }
            $value = self::read($text, $key[1], $depth + 1, $inCharacters);
            if ($value === null) {
                return null;
            }
            $values[$key[0]] = $value[0];
            $at = $value[1];
        }
        return ($text[$at] ?? '') === '}' ? [$values, $at + 1] : null;
    }
}
