<?php

declare(strict_types=1);

namespace Inferno\Support\QrCode;

/**
 * Builds the module matrix of one QR symbol: function patterns, codeword
 * placement, masking (with ISO/IEC 18004 penalty scoring) and the format
 * and version information.
 *
 * Coordinates are (x = column, y = row); matrices are indexed [y][x].
 *
 * @internal
 */
final class Symbol
{
    private const int PENALTY_N1 = 3;
    private const int PENALTY_N2 = 3;
    private const int PENALTY_N3 = 40;
    private const int PENALTY_N4 = 10;

    public readonly int $size;
    /** @var array<int, array<int, bool>> [y][x] */
    private array $modules;
    /** @var array<int, array<int, bool>> [y][x] */
    private array $isFunction;

    public function __construct(
        public readonly int $version,
        public readonly string $ecc,
    ) {
        $this->size = Tables::size($version);
        $row = array_fill(0, $this->size, false);
        $this->modules = array_fill(0, $this->size, $row);
        $this->isFunction = array_fill(0, $this->size, $row);
        $this->drawFunctionPatterns();
    }

    /**
     * Places the final codewords, picks the mask (lowest penalty, or
     * $forcedMask when given) and returns [mask, matrix].
     *
     * @param list<int> $codewords
     * @return array{0: int, 1: list<list<bool>>}
     */
    public function render(array $codewords, ?int $forcedMask = null): array
    {
        $this->drawCodewords($codewords);

        $mask = $forcedMask;
        if ($mask === null) {
            $best = PHP_INT_MAX;
            for ($candidate = 0; $candidate < 8; $candidate++) {
                $this->applyMask($candidate);
                $this->drawFormatBits($candidate);
                $penalty = $this->penalty();
                if ($penalty < $best) {
                    $best = $penalty;
                    $mask = $candidate;
                }
                $this->applyMask($candidate); // XOR again to undo
            }
        }

        $mask ??= 0;
        $this->applyMask($mask);
        $this->drawFormatBits($mask);
        return [$mask, array_map(array_values(...), array_values($this->modules))];
    }

    private function drawFunctionPatterns(): void
    {
        $size = $this->size;

        // Timing patterns (finders drawn afterwards overwrite their ends).
        for ($i = 0; $i < $size; $i++) {
            $this->setFunction(6, $i, $i % 2 === 0);
            $this->setFunction($i, 6, $i % 2 === 0);
        }

        // Finder patterns with their separators.
        $this->drawFinder(3, 3);
        $this->drawFinder($size - 4, 3);
        $this->drawFinder(3, $size - 4);

        // Alignment patterns, except where they would overlap the finders.
        $positions = Tables::alignmentPositions($this->version);
        $count = count($positions);
        for ($i = 0; $i < $count; $i++) {
            for ($j = 0; $j < $count; $j++) {
                $corner = ($i === 0 && $j === 0) || ($i === 0 && $j === $count - 1) || ($i === $count - 1 && $j === 0);
                if (!$corner) {
                    $this->drawAlignment($positions[$i], $positions[$j]);
                }
            }
        }

        // Reserve the format areas (real bits drawn once the mask is known) and draw version info.
        $this->drawFormatBits(0);
        $this->drawVersion();
    }

    private function drawFinder(int $cx, int $cy): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $x = $cx + $dx;
                $y = $cy + $dy;
                if ($x < 0 || $y < 0 || $x >= $this->size || $y >= $this->size) {
                    continue;
                }
                $distance = max(abs($dx), abs($dy));
                $this->setFunction($x, $y, $distance !== 2 && $distance !== 4);
            }
        }
    }

    private function drawAlignment(int $cx, int $cy): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $this->setFunction($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
            }
        }
    }

    /**
     * 15-bit format information: level and mask protected by BCH(15,5),
     * XORed with 0x5412; drawn twice around the finders.
     */
    private function drawFormatBits(int $mask): void
    {
        $data = Tables::ECC_FORMAT_BITS[$this->ecc] << 3 | $mask;
        $remainder = $data;
        for ($i = 0; $i < 10; $i++) {
            $remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);
        }
        $bits = ($data << 10 | $remainder) ^ 0x5412;
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;
        $size = $this->size;

        // Around the top-left finder.
        for ($i = 0; $i <= 5; $i++) {
            $this->setFunction(8, $i, $bit($i));
        }
        $this->setFunction(8, 7, $bit(6));
        $this->setFunction(8, 8, $bit(7));
        $this->setFunction(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->setFunction(14 - $i, 8, $bit($i));
        }

        // Split between the top-right and bottom-left finders.
        for ($i = 0; $i < 8; $i++) {
            $this->setFunction($size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->setFunction(8, $size - 15 + $i, $bit($i));
        }
        $this->setFunction(8, $size - 8, true); // the "dark module"
    }

    /**
     * 18-bit version information (versions 7+), BCH(18,6) protected,
     * drawn in two 6×3 blocks next to the top-right and bottom-left finders.
     */
    private function drawVersion(): void
    {
        if ($this->version < 7) {
            return;
        }
        $remainder = $this->version;
        for ($i = 0; $i < 12; $i++) {
            $remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1F25);
        }
        $bits = $this->version << 12 | $remainder;

        for ($i = 0; $i < 18; $i++) {
            $dark = (($bits >> $i) & 1) === 1;
            $a = $this->size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $this->setFunction($a, $b, $dark);
            $this->setFunction($b, $a, $dark);
        }
    }

    /**
     * Places codeword bits in the two-column zigzag, skipping function
     * modules. Leftover (remainder) modules stay light before masking.
     *
     * @param list<int> $codewords
     */
    private function drawCodewords(array $codewords): void
    {
        $totalBits = count($codewords) * 8;
        $i = 0;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5; // skip the vertical timing pattern column
            }
            $upward = (($right + 1) & 2) === 0;
            for ($vertical = 0; $vertical < $this->size; $vertical++) {
                $y = $upward ? $this->size - 1 - $vertical : $vertical;
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    if (!$this->isFunction[$y][$x] && $i < $totalBits) {
                        $this->modules[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    /** XORs the mask pattern onto every non-function module (self-inverse). */
    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->isFunction[$y][$x]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    7 => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                    default => throw new \LogicException("Invalid mask pattern {$mask}."),
                };
                if ($invert) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    /**
     * ISO/IEC 18004 §7.8.3 penalty: N1 runs of ≥5, N2 2×2 blocks, N3
     * finder-like 1:1:3:1:1 patterns with four light modules on one side
     * (the area outside the symbol counts as light), N4 dark/light balance.
     */
    private function penalty(): int
    {
        $size = $this->size;
        $modules = $this->modules;
        $result = 0;

        for ($y = 0; $y < $size; $y++) {
            $result += $this->linePenalty($modules[$y]);
        }
        for ($x = 0; $x < $size; $x++) {
            $result += $this->linePenalty(array_column($modules, $x));
        }

        for ($y = 0; $y < $size - 1; $y++) {
            $row = $modules[$y];
            $next = $modules[$y + 1];
            for ($x = 0; $x < $size - 1; $x++) {
                $color = $row[$x];
                if ($color === $row[$x + 1] && $color === $next[$x] && $color === $next[$x + 1]) {
                    $result += self::PENALTY_N2;
                }
            }
        }

        $dark = 0;
        foreach ($modules as $row) {
            $dark += count(array_filter($row));
        }
        $total = $size * $size;
        // Smallest k ≥ 0 with (45 - 5k)% ≤ dark/total ≤ (55 + 5k)%.
        $k = intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 1;
        return $result + $k * self::PENALTY_N4;
    }

    /**
     * N1 and N3 penalties of one row or column.
     *
     * @param array<int, bool> $line
     */
    private function linePenalty(array $line): int
    {
        $result = 0;
        $runColor = false;
        $runLength = 0;
        $history = [0, 0, 0, 0, 0, 0, 0];

        foreach ($line as $module) {
            if ($module === $runColor) {
                $runLength++;
                if ($runLength === 5) {
                    $result += self::PENALTY_N1;
                } elseif ($runLength > 5) {
                    $result++;
                }
            } else {
                $this->pushRun($runLength, $history);
                if (!$runColor) {
                    $result += $this->finderPatterns($history) * self::PENALTY_N3;
                }
                $runColor = $module;
                $runLength = 1;
            }
        }

        // Terminate: close a dark run, then add the light border beyond the edge.
        if ($runColor) {
            $this->pushRun($runLength, $history);
            $runLength = 0;
        }
        $runLength += $this->size;
        $this->pushRun($runLength, $history);
        return $result + $this->finderPatterns($history) * self::PENALTY_N3;
    }

    /**
     * @param list<int> $history most recent run first
     */
    private function pushRun(int $length, array &$history): void
    {
        if ($history[0] === 0) {
            $length += $this->size; // light border before the first run
        }
        array_pop($history);
        array_unshift($history, $length);
    }

    /**
     * Counts 1:1:3:1:1 (dark:light:dark:light:dark) patterns ending at the
     * light run just pushed, with ≥4 light units before and/or after.
     *
     * @param list<int> $history
     */
    private function finderPatterns(array $history): int
    {
        $n = $history[1];
        $core = $n > 0 && $history[2] === $n && $history[3] === $n * 3 && $history[4] === $n && $history[5] === $n;
        return ($core && $history[0] >= $n * 4 && $history[6] >= $n ? 1 : 0)
            + ($core && $history[6] >= $n * 4 && $history[0] >= $n ? 1 : 0);
    }

    private function setFunction(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }
}
