<?php

declare(strict_types=1);

namespace Inferno\I18n;

use Locale;

/**
 * What a language code says about writing: the code as HTML and browsers
 * know it, and the direction its script runs in.
 */
final class Language
{
    /** Letters of the scripts that run from right to left: Hebrew, Arabic, Syriac, Thaana, N'Ko, Adlam and their relatives. */
    private const string RIGHT_TO_LEFT = '\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFC}\x{10800}-\x{10FFF}\x{1E800}-\x{1EFFF}';

    /** "pt-BR" for our "pt_BR": the form of HTML's lang attribute, HTTP and JavaScript's Intl. */
    public static function tag(string $locale): string
    {
        return str_replace('_', '-', $locale);
    }

    public static function isRightToLeft(string $locale): bool
    {
        return Locale::isRightToLeft($locale);
    }

    /** The value of HTML's dir attribute. */
    public static function direction(string $locale): string
    {
        return self::isRightToLeft($locale) ? 'rtl' : 'ltr';
    }

    /**
     * A name or title as it goes into a sentence of this language. One that
     * runs the other way is marked as a unit of its own (Unicode's FIRST
     * STRONG ISOLATE and POP DIRECTIONAL ISOLATE), or it would tear the
     * numbers and punctuation next to it out of their places. Addresses stay
     * as they are: mail programs would take the marks for a part of them.
     */
    public static function isolate(string $locale, string $text): string
    {
        if (preg_match('~^https?://\S+$~D', $text) === 1) {
            return $text;
        }
        if (!self::isRightToLeft($locale)) {
            return mb_check_encoding($text, 'ASCII') || preg_match('/[' . self::RIGHT_TO_LEFT . ']/u', $text) !== 1 ? $text : "\u{2068}{$text}\u{2069}";
        }
        return preg_match('/(?![' . self::RIGHT_TO_LEFT . '])\p{L}/u', $text) === 1 ? "\u{2068}{$text}\u{2069}" : $text;
    }
}
