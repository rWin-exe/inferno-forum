<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Support;

use Inferno\Support\TextDiff;
use Inferno\Tests\Support\CpuTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TextDiffTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<array{0: string, 1: string}>}>
     */
    public static function cases(): iterable
    {
        yield 'identical' => ['Same text.', 'Same text.', [['=', 'Same text.']]];
        yield 'word replaced' => ['The brown fox', 'The red fox', [['=', 'The '], ['-', 'brown'], ['+', 'red'], ['=', ' fox']]];
        yield 'appended' => ['Hello', 'Hello world', [['=', 'Hello'], ['+', ' world']]];
        yield 'removed' => ['Hello cruel world', 'Hello world', [['=', 'Hello '], ['-', 'cruel '], ['=', 'world']]];
        yield 'from nothing' => ['', 'New', [['+', 'New']]];
        yield 'to nothing' => ['Old', '', [['-', 'Old']]];
        yield 'unicode words' => ['Grüße aus Köln', 'Grüße aus München', [['=', 'Grüße aus '], ['-', 'Köln'], ['+', 'München']]];
        yield 'punctuation is its own token' => ['Done.', 'Done!', [['=', 'Done'], ['-', '.'], ['+', '!']]];
    }

    /**
     * @param list<array{0: string, 1: string}> $expected
     */
    #[DataProvider('cases')]
    public function testDescribesTheChange(string $old, string $new, array $expected): void
    {
        self::assertSame($expected, TextDiff::words($old, $new));
    }

    public function testRandomEditsAlwaysRebuildBothTexts(): void
    {
        mt_srand(20261125);
        $words = ['alpha', 'beta', 'gamma', 'delta', 'ä', '日本', ' ', "\n", '.', ',', '**', 'code'];
        for ($round = 0; $round < 300; $round++) {
            $old = $this->randomText($words, mt_rand(0, 60));
            $new = $this->mutate($old, $words);
            $ops = TextDiff::words($old, $new);

            self::assertSame($old, $this->rebuild($ops, '-'), "old, round {$round}");
            self::assertSame($new, $this->rebuild($ops, '+'), "new, round {$round}");
        }
    }

    public function testHugeChangesStayBounded(): void
    {
        $old = str_repeat('a b ', 2_000);
        $new = str_repeat('c d ', 2_000);
        $started = CpuTime::used();

        $ops = TextDiff::words($old, $new);

        // Nothing in the middle is compared; only the shared trailing space is kept.
        self::assertSame([['-', rtrim($old)], ['+', rtrim($new)], ['=', ' ']], $ops);
        self::assertLessThan(1.0, CpuTime::used() - $started);
    }

    /**
     * @param list<array{0: string, 1: string}> $ops
     */
    private function rebuild(array $ops, string $side): string
    {
        return implode('', array_map(static fn (array $op): string => $op[0] === '=' || $op[0] === $side ? $op[1] : '', $ops));
    }

    /**
     * @param list<string> $words
     */
    private function randomText(array $words, int $length): string
    {
        $text = '';
        for ($i = 0; $i < $length; $i++) {
            $text .= $words[mt_rand(0, count($words) - 1)];
        }
        return $text;
    }

    /**
     * @param list<string> $words
     */
    private function mutate(string $text, array $words): string
    {
        $chars = mb_str_split($text);
        for ($edits = mt_rand(0, 5); $edits > 0; $edits--) {
            $at = mt_rand(0, count($chars));
            match (mt_rand(0, 2)) {
                0 => array_splice($chars, $at, 0, mb_str_split($this->randomText($words, mt_rand(1, 4)))),
                1 => array_splice($chars, $at, mt_rand(1, 6)),
                default => array_splice($chars, $at, mt_rand(1, 3), mb_str_split($this->randomText($words, 2))),
            };
        }
        return implode('', $chars);
    }
}
