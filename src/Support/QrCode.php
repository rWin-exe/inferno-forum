<?php

declare(strict_types=1);

namespace Inferno\Support;

use Inferno\Support\QrCode\BitBuffer;
use Inferno\Support\QrCode\EncodedQr;
use Inferno\Support\QrCode\ReedSolomon;
use Inferno\Support\QrCode\Symbol;
use Inferno\Support\QrCode\Tables;
use InvalidArgumentException;

/**
 * Dependency-free QR code encoder (ISO/IEC 18004), used to show
 * otpauth:// URIs when members enrol an authenticator app.
 *
 * Byte mode (UTF-8), versions 1–40, error-correction levels L/M/Q/H,
 * automatic smallest-version selection and penalty-based mask selection.
 * SVG output is a single path using currentColor and no inline styles, so
 * it works under a strict Content Security Policy. Scanners need dark
 * modules on a light background: render it inside a light container.
 */
final class QrCode
{
    private const int QUIET_ZONE = 4;
    private const int PAD_A = 0xEC;
    private const int PAD_B = 0x11;

    /**
     * @return list<list<bool>> [row][column], true = dark, without quiet zone
     */
    public static function matrix(string $data, string $ecc = 'M'): array
    {
        return self::encode($data, $ecc)->matrix;
    }

    public static function svg(string $data, string $ecc = 'M', string $label = 'QR code'): string
    {
        $matrix = self::matrix($data, $ecc);
        $size = count($matrix);
        $path = '';
        foreach ($matrix as $y => $row) {
            $x = 0;
            while ($x < $size) {
                if (!$row[$x]) {
                    $x++;
                    continue;
                }
                $start = $x;
                while ($x < $size && $row[$x]) {
                    $x++;
                }
                $run = $x - $start;
                $path .= 'M' . ($start + self::QUIET_ZONE) . ' ' . ($y + self::QUIET_ZONE) . 'h' . $run . 'v1h-' . $run . 'z';
            }
        }

        $dimension = $size + 2 * self::QUIET_ZONE;
        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %1$d" shape-rendering="crispEdges" role="img" aria-label="%2$s"><path fill="currentColor" d="%3$s"/></svg>',
            $dimension,
            htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'),
            $path,
        );
    }

    /**
     * Full encoding with introspection of the chosen parameters.
     *
     * @param int|null $mask force a mask pattern (0–7) instead of penalty-based selection
     * @param int $minVersion smallest version to consider (1–40)
     * @throws InvalidArgumentException when the level is unknown or the data does not fit in version 40
     */
    public static function encode(string $data, string $ecc = 'M', ?int $mask = null, int $minVersion = 1): EncodedQr
    {
        $ecc = strtoupper($ecc);
        if (!isset(Tables::ECC_FORMAT_BITS[$ecc])) {
            throw new InvalidArgumentException("Unknown error correction level '{$ecc}'; expected L, M, Q or H.");
        }
        if ($mask !== null && ($mask < 0 || $mask > 7)) {
            throw new InvalidArgumentException('Mask pattern must be between 0 and 7.');
        }
        if ($minVersion < 1 || $minVersion > 40) {
            throw new InvalidArgumentException('Version must be between 1 and 40.');
        }

        $length = strlen($data);
        $version = null;
        for ($candidate = $minVersion; $candidate <= 40; $candidate++) {
            $needed = 4 + Tables::byteCountBits($candidate) + 8 * $length;
            if ($needed <= 8 * Tables::dataCodewords($candidate, $ecc)) {
                $version = $candidate;
                break;
            }
        }
        if ($version === null) {
            throw new InvalidArgumentException(sprintf(
                'Data too long for a QR code: %d bytes exceed the %d-byte capacity at level %s.',
                $length,
                intdiv(8 * Tables::dataCodewords(40, $ecc) - 4 - 16, 8),
                $ecc,
            ));
        }

        $codewords = self::interleave(self::dataCodewords($data, $version, $ecc), $version, $ecc);
        [$chosenMask, $matrix] = new Symbol($version, $ecc)->render($codewords, $mask);

        return new EncodedQr($version, $ecc, $chosenMask, $matrix);
    }

    /**
     * Mode indicator, character count, data, terminator, bit padding and pad
     * codewords, as bytes.
     *
     * @return list<int>
     */
    private static function dataCodewords(string $data, int $version, string $ecc): array
    {
        $capacityBits = 8 * Tables::dataCodewords($version, $ecc);

        $bits = new BitBuffer();
        $bits->append(0b0100, 4); // byte mode
        $bits->append(strlen($data), Tables::byteCountBits($version));
        $length = strlen($data);
        for ($i = 0; $i < $length; $i++) {
            $bits->append(ord($data[$i]), 8);
        }
        $bits->append(0, min(4, $capacityBits - $bits->length()));
        $bits->append(0, (8 - $bits->length() % 8) % 8);

        $bytes = $bits->bytes();
        for ($pad = self::PAD_A; count($bytes) < $capacityBits / 8; $pad ^= self::PAD_A ^ self::PAD_B) {
            $bytes[] = $pad;
        }
        return $bytes;
    }

    /**
     * Splits data into blocks, appends Reed–Solomon codewords per block and
     * interleaves data then EC codewords column by column.
     *
     * @param list<int> $data
     * @return list<int>
     */
    private static function interleave(array $data, int $version, string $ecc): array
    {
        ['ec' => $ecLength, 'blocks' => $sizes] = Tables::blocks($version, $ecc);

        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;
        foreach ($sizes as $size) {
            $block = array_slice($data, $offset, $size);
            $offset += $size;
            $dataBlocks[] = $block;
            $ecBlocks[] = ReedSolomon::remainder($block, $ecLength);
        }

        $result = [];
        $longest = 0;
        foreach ($sizes as $size) {
            $longest = max($longest, $size);
        }
        for ($i = 0; $i < $longest; $i++) {
            foreach ($dataBlocks as $block) {
                if (isset($block[$i])) {
                    $result[] = $block[$i];
                }
            }
        }
        for ($i = 0; $i < $ecLength; $i++) {
            foreach ($ecBlocks as $block) {
                $result[] = $block[$i];
            }
        }

        \assert(count($result) === intdiv(Tables::rawDataModules($version), 8));
        return $result;
    }
}
