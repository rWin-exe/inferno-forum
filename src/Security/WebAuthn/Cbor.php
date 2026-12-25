<?php

declare(strict_types=1);

namespace Inferno\Security\WebAuthn;

use Inferno\Support\Bytes;

/**
 * A strict decoder for the CBOR that authenticators send (RFC 8949):
 * definite lengths only, bounded nesting, every length checked against the
 * input. Byte and text strings both decode to PHP strings; maps keep
 * integer and string keys.
 */
final class Cbor
{
    private const int MAX_DEPTH = 16;

    /** Decodes one complete CBOR item; trailing bytes are an error. */
    public static function decode(string $data): mixed
    {
        $offset = 0;
        $value = self::decodeAt($data, $offset);
        if ($offset !== strlen($data)) {
            throw new WebAuthnException('Unexpected data after the CBOR item.');
        }
        return $value;
    }

    /**
     * Decodes the item starting at $offset and moves $offset past it, so the
     * caller learns how long it was.
     */
    public static function decodeAt(string $data, int &$offset, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new WebAuthnException('CBOR is nested too deeply.');
        }
        $initial = ord(self::take($data, $offset, 1));
        $major = $initial >> 5;
        $info = $initial & 0x1f;

        if ($major === 7) {
            return match ($info) {
                20 => false,
                21 => true,
                22, 23 => null,
                default => throw new WebAuthnException('Unsupported CBOR simple value or float.'),
            };
        }
        $argument = self::argument($data, $offset, $info);

        return match ($major) {
            0 => $argument,
            1 => -1 - $argument,
            2, 3 => self::take($data, $offset, $argument),
            4 => self::array($data, $offset, $argument, $depth),
            5 => self::map($data, $offset, $argument, $depth),
            default => self::decodeAt($data, $offset, $depth + 1), // major type 6, a tag: its content counts
        };
    }

    private static function argument(string $data, int &$offset, int $info): int
    {
        $value = match (true) {
            $info < 24 => $info,
            $info === 24 => ord(self::take($data, $offset, 1)),
            $info === 25 => Bytes::unsigned('n', self::take($data, $offset, 2)),
            $info === 26 => Bytes::unsigned('N', self::take($data, $offset, 4)),
            $info === 27 => Bytes::unsigned('J', self::take($data, $offset, 8)),
            default => throw new WebAuthnException('Indefinite or reserved CBOR lengths are not accepted.'),
        };
        if ($value < 0) {
            throw new WebAuthnException('CBOR number out of range.');
        }
        return $value;
    }

    /**
     * @return list<mixed>
     */
    private static function array(string $data, int &$offset, int $count, int $depth): array
    {
        self::assertCount($data, $offset, $count);
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = self::decodeAt($data, $offset, $depth + 1);
        }
        return $items;
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function map(string $data, int &$offset, int $count, int $depth): array
    {
        self::assertCount($data, $offset, $count);
        $map = [];
        for ($i = 0; $i < $count; $i++) {
            $key = self::decodeAt($data, $offset, $depth + 1);
            if (!is_int($key) && !is_string($key)) {
                throw new WebAuthnException('Unsupported CBOR map key.');
            }
            if (array_key_exists($key, $map)) {
                throw new WebAuthnException('Duplicate CBOR map key.');
            }
            $map[$key] = self::decodeAt($data, $offset, $depth + 1);
        }
        return $map;
    }

    /** Every item takes at least one byte, so a count beyond the input is a lie. */
    private static function assertCount(string $data, int $offset, int $count): void
    {
        if ($count > strlen($data) - $offset) {
            throw new WebAuthnException('CBOR length exceeds the data.');
        }
    }

    private static function take(string $data, int &$offset, int $length): string
    {
        if ($length < 0 || $offset + $length > strlen($data)) {
            throw new WebAuthnException('CBOR data ends early.');
        }
        $chunk = substr($data, $offset, $length);
        $offset += $length;
        return $chunk;
    }
}
