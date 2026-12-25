<?php

declare(strict_types=1);

namespace Inferno\Support\QrCode;

/**
 * Reed–Solomon error correction over GF(2^8) with the QR code primitive
 * polynomial x^8 + x^4 + x^3 + x^2 + 1 (0x11D) and generator roots α^0…α^(n-1).
 *
 * @internal
 */
final class ReedSolomon
{
    /** @var array<int, int> i => α^i for i in 0..511 (doubled so log sums need no modulo) */
    private static array $exp = [];
    /** @var array<int, int> x => log_α(x) for x in 1..255 */
    private static array $log = [];
    /** @var array<int, list<int>> degree => generator coefficients (highest degree first, monic term omitted) */
    private static array $generators = [];

    /**
     * Computes the $degree error-correction codewords for $data.
     *
     * @param list<int> $data bytes
     * @return list<int>
     */
    public static function remainder(array $data, int $degree): array
    {
        self::init();
        $divisor = self::$generators[$degree] ??= self::generator($degree);

        $result = array_fill(0, $degree, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ $result[0];
            array_shift($result);
            $result[] = 0;
            if ($factor === 0) {
                continue;
            }
            $logFactor = self::$log[$factor];
            foreach ($divisor as $i => $coefficient) {
                if ($coefficient !== 0) {
                    $result[$i] ^= self::$exp[self::$log[$coefficient] + $logFactor];
                }
            }
        }
        return array_values($result);
    }

    public static function multiply(int $a, int $b): int
    {
        self::init();
        return $a === 0 || $b === 0 ? 0 : self::$exp[self::$log[$a] + self::$log[$b]];
    }

    /**
     * Product of (x - α^i) for i in 0..$degree-1, coefficients from the
     * highest degree downwards, without the leading 1.
     *
     * @return list<int>
     */
    private static function generator(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::multiply($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = self::multiply($root, 0x02);
        }
        return array_values($result);
    }

    private static function init(): void
    {
        if (self::$exp !== []) {
            return;
        }
        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if (($x & 0x100) !== 0) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }
        self::$exp = $exp;
        self::$log = $log;
    }
}
