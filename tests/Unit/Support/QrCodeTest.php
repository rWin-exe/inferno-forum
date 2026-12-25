<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Support;

use Inferno\Support\QrCode;
use Inferno\Support\QrCode\Tables;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The fixtures were produced by an independent implementation
 * (python-qrcode, forced to the same version / level / mask, byte mode);
 * the same inputs were also cross-checked against Nayuki's qrcodegen (same
 * mask choice and identical matrix) and decoded with zxing-cpp.
 */
final class QrCodeTest extends TestCase
{
    /**
     * @return iterable<string, array{array{label: string, ecc: string, data_base64: string, version: int, mask: int, matrix: list<string>}}>
     */
    public static function referenceSymbols(): iterable
    {
        foreach (glob(__DIR__ . '/fixtures/qr-*.json') ?: [] as $file) {
            $fixture = json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
            yield $fixture['label'] => [$fixture];
        }
    }

    /**
     * @param array{label: string, ecc: string, data_base64: string, version: int, mask: int, matrix: list<string>} $fixture
     */
    #[DataProvider('referenceSymbols')]
    public function testMatchesReferenceImplementationModuleForModule(array $fixture): void
    {
        $data = base64_decode($fixture['data_base64'], true);
        self::assertIsString($data);

        $encoded = QrCode::encode($data, $fixture['ecc']);

        self::assertSame($fixture['version'], $encoded->version, 'smallest fitting version');
        self::assertSame($fixture['mask'], $encoded->mask, 'penalty-based mask choice');
        self::assertSame(4 * $fixture['version'] + 17, $encoded->size);
        self::assertSame($fixture['matrix'], self::rows($encoded->matrix));
        self::assertSame($encoded->matrix, QrCode::matrix($data, $fixture['ecc']));
    }

    public function testReferenceFixturesArePresent(): void
    {
        self::assertGreaterThanOrEqual(10, iterator_count(self::referenceSymbols()));
    }

    public function testBlockTablesAreConsistentForEveryVersionAndLevel(): void
    {
        foreach (range(1, 40) as $version) {
            $codewords = intdiv(Tables::rawDataModules($version), 8);
            foreach (['L', 'M', 'Q', 'H'] as $ecc) {
                ['ec' => $ec, 'blocks' => $blocks] = Tables::blocks($version, $ecc);
                self::assertSame($codewords, array_sum($blocks) + $ec * count($blocks), "v{$version}-{$ecc}");
                self::assertLessThanOrEqual(1, max($blocks) - min($blocks), "v{$version}-{$ecc} block sizes differ by at most one");
            }
        }
    }

    /**
     * Byte-mode capacities from ISO/IEC 18004 Table 7, including the jump of
     * the character-count indicator from 8 to 16 bits at version 10.
     *
     * @return iterable<string, array{string, int, int}>
     */
    public static function capacities(): iterable
    {
        yield '1-L' => ['L', 17, 1];
        yield '1-M' => ['M', 14, 1];
        yield '1-Q' => ['Q', 11, 1];
        yield '1-H' => ['H', 7, 1];
        yield '9-L' => ['L', 230, 9];
        yield '10-L' => ['L', 271, 10];
        yield '40-L' => ['L', 2953, 40];
        yield '40-M' => ['M', 2331, 40];
        yield '40-Q' => ['Q', 1663, 40];
        yield '40-H' => ['H', 1273, 40];
    }

    #[DataProvider('capacities')]
    public function testChoosesTheSmallestVersionAtCapacityBoundaries(string $ecc, int $capacity, int $version): void
    {
        self::assertSame($version, QrCode::encode(str_repeat('a', $capacity), $ecc)->version);
        if ($version < 40) {
            self::assertSame($version + 1, QrCode::encode(str_repeat('a', $capacity + 1), $ecc)->version);
        }
    }

    public function testRejectsDataBeyondVersion40Capacity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        QrCode::encode(str_repeat('a', 1274), 'H');
    }

    public function testRejectsUnknownLevelAndMask(): void
    {
        try {
            QrCode::encode('x', 'X');
            self::fail('Expected exception for unknown level');
        } catch (InvalidArgumentException) {
        }
        $this->expectException(InvalidArgumentException::class);
        QrCode::encode('x', 'M', mask: 8);
    }

    public function testFormatInformationEncodesLevelAndMaskInBothCopies(): void
    {
        $levels = ['L' => 1, 'M' => 0, 'Q' => 3, 'H' => 2];
        foreach ($levels as $ecc => $levelBits) {
            foreach ([0, 5] as $mask) {
                $qr = QrCode::encode('Inferno', $ecc, mask: $mask);
                [$first, $second] = self::formatCopies($qr->matrix);

                self::assertSame($first, $second, "both copies agree ({$ecc}, mask {$mask})");
                $decoded = $first ^ 0x5412;
                self::assertSame($levelBits << 3 | $mask, $decoded >> 10, "level and mask ({$ecc}, mask {$mask})");
                self::assertSame(0, self::bchRemainder($decoded, 0x537, 10), 'valid BCH(15,5) code word');
                self::assertTrue($qr->matrix[$qr->size - 8][8], 'dark module');
            }
        }
    }

    public function testVersionInformationIsPresentFromVersion7(): void
    {
        $qr = QrCode::encode(str_repeat('v', 300), 'L'); // version 11
        self::assertGreaterThanOrEqual(7, $qr->version);

        $topRight = 0;
        $bottomLeft = 0;
        for ($i = 0; $i < 18; $i++) {
            $a = $qr->size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $topRight |= ($qr->matrix[$b][$a] ? 1 : 0) << $i;
            $bottomLeft |= ($qr->matrix[$a][$b] ? 1 : 0) << $i;
        }
        self::assertSame($topRight, $bottomLeft);
        self::assertSame($qr->version, $topRight >> 12);
        self::assertSame(0, self::bchRemainder($topRight, 0x1F25, 12), 'valid BCH(18,6) code word');
    }

    public function testFinderAndTimingPatterns(): void
    {
        $matrix = QrCode::matrix('timing');
        $size = count($matrix);
        $finder = ['1111111', '1000001', '1011101', '1011101', '1011101', '1000001', '1111111'];

        foreach ([[0, 0], [0, $size - 7], [$size - 7, 0]] as [$top, $left]) {
            $block = [];
            for ($y = 0; $y < 7; $y++) {
                $block[] = implode('', array_map(static fn (bool $m): string => $m ? '1' : '0', array_slice($matrix[$top + $y], $left, 7)));
            }
            self::assertSame($finder, $block);
        }
        for ($i = 8; $i < $size - 8; $i++) {
            self::assertSame($i % 2 === 0, $matrix[6][$i], "row timing at {$i}");
            self::assertSame($i % 2 === 0, $matrix[$i][6], "column timing at {$i}");
        }
    }

    public function testSvgIsASingleCspSafePathCoveringExactlyTheDarkModules(): void
    {
        $data = 'otpauth://totp/Inferno:alice?secret=JBSWY3DPEHPK3PXP&issuer=Inferno';
        $label = 'Scan "me" <now> & enrol';
        $svg = QrCode::svg($data, 'M', $label);
        $matrix = QrCode::matrix($data, 'M');
        $size = count($matrix);
        $dimension = $size + 8;

        self::assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg"', $svg);
        self::assertStringContainsString(sprintf('viewBox="0 0 %1$d %1$d"', $dimension), $svg);
        self::assertStringContainsString('shape-rendering="crispEdges"', $svg);
        self::assertStringContainsString('role="img"', $svg);
        self::assertStringContainsString('aria-label="Scan &quot;me&quot; &lt;now&gt; &amp; enrol"', $svg);
        self::assertSame(1, substr_count($svg, '<path '));
        self::assertStringContainsString('fill="currentColor"', $svg);
        self::assertStringNotContainsString('style', $svg);
        self::assertStringNotContainsString('<script', $svg);

        // Rebuild the matrix from the path and compare.
        self::assertSame(1, preg_match('/ d="([^"]*)"/', $svg, $m));
        $rebuilt = array_fill(0, $size, array_fill(0, $size, false));
        $remaining = preg_replace_callback('/M(\d+) (\d+)h(\d+)v1h-\3z/', static function (array $run) use (&$rebuilt): string {
            [$x, $y, $length] = [(int) $run[1] - 4, (int) $run[2] - 4, (int) $run[3]];
            for ($i = 0; $i < $length; $i++) {
                $rebuilt[$y][$x + $i] = true;
            }
            return '';
        }, $m[1]);
        self::assertSame('', $remaining, 'path consists only of row runs');
        self::assertSame($matrix, $rebuilt);
    }

    /**
     * @param list<list<bool>> $matrix
     * @return list<string>
     */
    private static function rows(array $matrix): array
    {
        return array_map(static fn (array $row): string => implode('', array_map(static fn (bool $m): string => $m ? '1' : '0', $row)), $matrix);
    }

    /**
     * Reads both 15-bit format information copies (bit 0 first).
     *
     * @param list<list<bool>> $matrix
     * @return array{0: int, 1: int}
     */
    private static function formatCopies(array $matrix): array
    {
        $size = count($matrix);
        $positionsA = [];
        for ($i = 0; $i <= 5; $i++) {
            $positionsA[] = [8, $i];
        }
        $positionsA[] = [8, 7];
        $positionsA[] = [8, 8];
        $positionsA[] = [7, 8];
        for ($i = 9; $i < 15; $i++) {
            $positionsA[] = [14 - $i, 8];
        }

        $positionsB = [];
        for ($i = 0; $i < 8; $i++) {
            $positionsB[] = [$size - 1 - $i, 8];
        }
        for ($i = 8; $i < 15; $i++) {
            $positionsB[] = [8, $size - 15 + $i];
        }

        $read = static function (array $positions) use ($matrix): int {
            $bits = 0;
            foreach ($positions as $i => [$x, $y]) {
                $bits |= ($matrix[$y][$x] ? 1 : 0) << $i;
            }
            return $bits;
        };
        return [$read($positionsA), $read($positionsB)];
    }

    private static function bchRemainder(int $codeword, int $generator, int $degree): int
    {
        $generatorLength = $degree + 1;
        for ($bit = 30; $bit >= $degree; $bit--) {
            if ((($codeword >> $bit) & 1) === 1) {
                $codeword ^= $generator << ($bit - $degree);
            }
        }
        return $codeword & ((1 << $generatorLength) - 1);
    }
}
