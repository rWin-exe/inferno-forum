<?php

declare(strict_types=1);

namespace Inferno\Support;

/**
 * Word-level differences between two texts, for edit histories.
 *
 * The common beginning and end are cut off first, so the usual small edit
 * stays cheap. The changed middle is compared with a longest-common-
 * subsequence table only up to MAX_CELLS; beyond that it is shown as
 * replaced as a whole, which keeps time and memory bounded for any input.
 */
final class TextDiff
{
    public const int MAX_CELLS = 250_000;

    /**
     * @return list<array{0: '='|'-'|'+', 1: string}> operations in order: kept, removed or added text
     */
    public static function words(string $old, string $new): array
    {
        $a = self::tokens($old);
        $b = self::tokens($new);
        $lengthA = count($a);
        $lengthB = count($b);

        $prefix = 0;
        while ($prefix < $lengthA && $prefix < $lengthB && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        $suffix = 0;
        while ($suffix < $lengthA - $prefix && $suffix < $lengthB - $prefix && $a[$lengthA - 1 - $suffix] === $b[$lengthB - 1 - $suffix]) {
            $suffix++;
        }

        $ops = [];
        if ($prefix > 0) {
            $ops[] = ['=', implode('', array_slice($a, 0, $prefix))];
        }
        array_push($ops, ...self::middle(array_slice($a, $prefix, $lengthA - $prefix - $suffix), array_slice($b, $prefix, $lengthB - $prefix - $suffix)));
        if ($suffix > 0) {
            $ops[] = ['=', implode('', array_slice($a, $lengthA - $suffix))];
        }
        return self::merge($ops);
    }

    /**
     * Words, runs of whitespace and single other characters.
     *
     * @return list<string>
     */
    private static function tokens(string $text): array
    {
        preg_match_all('/\s+|[\p{L}\p{N}_]+|[^\s\p{L}\p{N}_]/u', $text, $matches);
        return $matches[0];
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{0: '='|'-'|'+', 1: string}>
     */
    private static function middle(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        if ($n === 0) {
            return $m === 0 ? [] : [['+', implode('', $b)]];
        }
        if ($m === 0) {
            return [['-', implode('', $a)]];
        }
        if ($n * $m > self::MAX_CELLS) {
            return [['-', implode('', $a)], ['+', implode('', $b)]];
        }

        // Suffix LCS lengths in one flat list: $lcs[$i * $width + $j] for a[i..] and b[j..].
        $width = $m + 1;
        $lcs = array_fill(0, ($n + 1) * $width, 0);
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i * $width + $j] = $a[$i] === $b[$j]
                    ? $lcs[($i + 1) * $width + $j + 1] + 1
                    : max($lcs[($i + 1) * $width + $j], $lcs[$i * $width + $j + 1]);
            }
        }

        $ops = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $ops[] = ['=', $a[$i++]];
                $j++;
            } elseif ($lcs[($i + 1) * $width + $j] >= $lcs[$i * $width + $j + 1]) {
                $ops[] = ['-', $a[$i++]];
            } else {
                $ops[] = ['+', $b[$j++]];
            }
        }
        for (; $i < $n; $i++) {
            $ops[] = ['-', $a[$i]];
        }
        for (; $j < $m; $j++) {
            $ops[] = ['+', $b[$j]];
        }
        return $ops;
    }

    /**
     * Joins neighbouring operations of the same kind.
     *
     * @param list<array{0: '='|'-'|'+', 1: string}> $ops
     * @return list<array{0: '='|'-'|'+', 1: string}>
     */
    private static function merge(array $ops): array
    {
        $merged = [];
        foreach ($ops as [$op, $text]) {
            $last = array_key_last($merged);
            if ($last !== null && $merged[$last][0] === $op) {
                $merged[$last][1] .= $text;
            } else {
                $merged[] = [$op, $text];
            }
        }
        return $merged;
    }
}
