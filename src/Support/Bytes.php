<?php

declare(strict_types=1);

namespace Inferno\Support;

use RangeException;
use UnexpectedValueException;

/**
 * Checked conversions between integers and binary strings, for the formats
 * that are read and written byte by byte (WebAuthn, Web Push).
 */
final class Bytes
{
    private const array SIZES = ['n' => 2, 'N' => 4, 'J' => 8];

    /** The byte with this value. A value that does not fit is a bug, not input. */
    public static function byte(int $value): string
    {
        if ($value < 0 || $value > 255) {
            throw new RangeException("{$value} does not fit in one byte.");
        }
        return chr($value);
    }

    /**
     * Reads a big-endian unsigned integer from the start of $bytes: 'n' takes
     * 2 bytes, 'N' 4 and 'J' 8. Eight-byte values from 2^63 on do not fit in a
     * PHP integer and come back negative; callers that accept 'J' check for that.
     */
    public static function unsigned(string $format, string $bytes): int
    {
        $size = self::SIZES[$format] ?? throw new UnexpectedValueException("Unknown number format '{$format}'.");
        if (strlen($bytes) < $size) {
            throw new UnexpectedValueException("A number in format '{$format}' needs {$size} bytes.");
        }
        $values = unpack($format, $bytes);
        $value = is_array($values) ? ($values[1] ?? null) : null;
        if (!is_int($value)) {
            throw new UnexpectedValueException("The bytes do not hold a number in format '{$format}'.");
        }
        return $value;
    }
}
