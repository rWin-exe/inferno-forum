<?php

declare(strict_types=1);

namespace Inferno\I18n;

/**
 * Two made-up languages for developers (config app.pseudo_locales), made
 * from the English phrases as they are read:
 *
 * - en_XA writes them with accents, a third longer and in brackets:
 *   "[Ñéŵ ţĥŕéåð one]". Text without accents is not translatable yet, a
 *   missing bracket has been cut off, and a layout that survives it has
 *   room for German or Finnish.
 * - ar_XB runs from right to left, with every word turned around. What
 *   still stands on the left was forgotten in the styles.
 *
 * Their codes are the ones Android and Chromium use for the same purpose.
 */
final class PseudoLocale
{
    public const string ACCENTS = 'en_XA';
    public const string MIRRORED = 'ar_XB';

    private const array LETTERS = [
        'a' => 'å', 'b' => 'ƀ', 'c' => 'ç', 'd' => 'ð', 'e' => 'é', 'f' => 'ƒ', 'g' => 'ĝ', 'h' => 'ĥ', 'i' => 'î', 'j' => 'ĵ', 'k' => 'ķ', 'l' => 'ļ', 'm' => 'ɱ',
        'n' => 'ñ', 'o' => 'ö', 'p' => 'þ', 'q' => 'ǫ', 'r' => 'ŕ', 's' => 'š', 't' => 'ţ', 'u' => 'û', 'v' => 'ṽ', 'w' => 'ŵ', 'x' => 'ẋ', 'y' => 'ý', 'z' => 'ž',
        'A' => 'Å', 'B' => 'Ɓ', 'C' => 'Ç', 'D' => 'Ð', 'E' => 'É', 'F' => 'Ƒ', 'G' => 'Ĝ', 'H' => 'Ĥ', 'I' => 'Î', 'J' => 'Ĵ', 'K' => 'Ķ', 'L' => 'Ļ', 'M' => 'Ṁ',
        'N' => 'Ñ', 'O' => 'Ö', 'P' => 'Þ', 'Q' => 'Ǫ', 'R' => 'Ŕ', 'S' => 'Š', 'T' => 'Ţ', 'U' => 'Û', 'V' => 'Ṽ', 'W' => 'Ŵ', 'X' => 'Ẋ', 'Y' => 'Ý', 'Z' => 'Ž',
    ];
    private const array FILLER = ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten'];

    /** @return list<string> */
    public static function all(): array
    {
        return [self::MIRRORED, self::ACCENTS];
    }

    public static function is(string $locale): bool
    {
        return $locale === self::ACCENTS || $locale === self::MIRRORED;
    }

    /** An English phrase in one of the two; its placeholders stay as they are. */
    public static function phrase(string $locale, string $pattern): string
    {
        if ($locale === self::MIRRORED) {
            return PhrasePlaceholders::mapText(
                $pattern,
                // Around each word: a mark that counts as a letter of such a script (RIGHT-TO-LEFT MARK),
                // then RIGHT-TO-LEFT OVERRIDE … POP DIRECTIONAL FORMATTING, which turns the word around.
                static fn (string $text): string => (string) preg_replace('/\p{L}(?:[\p{L}\p{N}\'’.-]*[\p{L}\p{N}])?/u', "\u{200F}\u{202E}$0\u{202C}\u{200F}", strtr($text, ['→' => '←', '←' => '→'])),
            );
        }
        $letters = 0;
        $accented = PhrasePlaceholders::mapText($pattern, static function (string $text) use (&$letters): string {
            $letters += mb_strlen($text);
            return strtr($text, self::LETTERS);
        });
        $filler = '';
        for ($i = 0; mb_strlen($filler) < $letters * 0.3; $i++) {
            $filler .= ' ' . self::FILLER[$i % count(self::FILLER)];
        }
        return "[{$accented}{$filler}]";
    }
}
