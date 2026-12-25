<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

use IntlChar;

/**
 * UTF-8 aware character inspection used for CommonMark flanking rules.
 *
 * @internal
 */
final class Chars
{
    public const string ASCII_PUNCTUATION = '!"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~';

    /** The character ending right before byte offset $pos ('' at the start). */
    public static function before(string $s, int $pos): string
    {
        if ($pos <= 0) {
            return '';
        }
        $start = $pos - 1;
        $limit = max(0, $pos - 4);
        while ($start > $limit && (ord($s[$start]) & 0xC0) === 0x80) {
            $start--;
        }
        return substr($s, $start, $pos - $start);
    }

    /** The character starting at byte offset $pos ('' at the end). */
    public static function at(string $s, int $pos): string
    {
        if ($pos >= strlen($s)) {
            return '';
        }
        $byte = ord($s[$pos]);
        $length = match (true) {
            $byte < 0x80 => 1,
            $byte >= 0xF0 => 4,
            $byte >= 0xE0 => 3,
            $byte >= 0xC0 => 2,
            default => 1,
        };
        return substr($s, $pos, $length);
    }

    /** Unicode whitespace; the start/end of the text counts as whitespace. */
    public static function isWhitespace(string $char): bool
    {
        if ($char === '' || $char === ' ' || $char === "\t" || $char === "\n" || $char === "\f" || $char === "\r") {
            return true;
        }
        if (strlen($char) === 1) {
            return false;
        }
        return IntlChar::charType($char) === IntlChar::CHAR_CATEGORY_SPACE_SEPARATOR;
    }

    /** Unicode punctuation or symbol (CommonMark 0.31 definition). */
    public static function isPunctuation(string $char): bool
    {
        if ($char === '') {
            return false;
        }
        if (strlen($char) === 1) {
            return str_contains(self::ASCII_PUNCTUATION, $char);
        }
        return in_array(IntlChar::charType($char), [
            IntlChar::CHAR_CATEGORY_CONNECTOR_PUNCTUATION,
            IntlChar::CHAR_CATEGORY_DASH_PUNCTUATION,
            IntlChar::CHAR_CATEGORY_START_PUNCTUATION,
            IntlChar::CHAR_CATEGORY_END_PUNCTUATION,
            IntlChar::CHAR_CATEGORY_INITIAL_PUNCTUATION,
            IntlChar::CHAR_CATEGORY_FINAL_PUNCTUATION,
            IntlChar::CHAR_CATEGORY_OTHER_PUNCTUATION,
            IntlChar::CHAR_CATEGORY_MATH_SYMBOL,
            IntlChar::CHAR_CATEGORY_CURRENCY_SYMBOL,
            IntlChar::CHAR_CATEGORY_MODIFIER_SYMBOL,
            IntlChar::CHAR_CATEGORY_OTHER_SYMBOL,
        ], true);
    }
}
