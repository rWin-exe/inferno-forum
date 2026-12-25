<?php

declare(strict_types=1);

namespace Inferno\Support;

use Normalizer;
use Transliterator;

/**
 * Unicode-aware string helpers. All length/truncation work on grapheme
 * clusters so user-visible text (emoji, combining marks) is never split.
 */
final class Str
{
    private static ?Transliterator $slugTransliterator = null;

    /**
     * URL slug: transliterated to ASCII, lowercase, hyphen separated.
     * Returns '' when nothing usable remains (e.g. purely CJK input without
     * a transliteration), in which case callers omit the slug segment.
     */
    public static function slug(string $text, int $maxLength = 80): string
    {
        if (preg_match('/[^\x00-\x7F]/', $text) === 1) {
            // Building the ICU transliterator is costly (milliseconds in a fresh process),
            // so it is only created for text that actually needs it.
            self::$slugTransliterator ??= Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
            $ascii = self::$slugTransliterator?->transliterate($text) ?: strtolower($text);
        } else {
            $ascii = strtolower($text);
        }

        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', $ascii) ?? '', '-');

        if (strlen($slug) > $maxLength) {
            $slug = rtrim(substr($slug, 0, $maxLength), '-');
            $cut = strrpos($slug, '-');
            if ($cut !== false && $cut > $maxLength / 2) {
                $slug = substr($slug, 0, $cut);
            }
        }
        return $slug;
    }

    public static function length(string $text): int
    {
        $length = grapheme_strlen($text);
        return is_int($length) ? $length : mb_strlen($text);
    }

    /**
     * Truncates to at most $limit graphemes, preferring a word boundary.
     */
    public static function limit(string $text, int $limit, string $ellipsis = '…'): string
    {
        if (self::length($text) <= $limit) {
            return $text;
        }
        $cut = grapheme_substr($text, 0, $limit);
        if ($cut === false) {
            $cut = mb_substr($text, 0, $limit);
        }
        $space = mb_strrpos($cut, ' ');
        if ($space !== false && $space > (int) ($limit * 0.6)) {
            $cut = mb_substr($cut, 0, $space);
        }
        return rtrim($cut, " \t\n.,;:!?-") . $ellipsis;
    }

    /**
     * Collapses all whitespace (including newlines) to single spaces.
     */
    public static function squish(string $text): string
    {
        return mb_trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }

    /**
     * A window of the text around the first of the words found, on one line,
     * with an ellipsis where it was cut; the start of the text when none of
     * them occurs.
     *
     * @param list<string> $words
     */
    public static function excerpt(string $text, array $words, int $length = 260): string
    {
        $text = self::squish($text);
        $position = null;
        foreach ($words as $word) {
            $found = $word !== '' ? mb_stripos($text, $word) : false;
            if ($found !== false && ($position === null || $found < $position)) {
                $position = $found;
            }
        }
        $start = max(0, ($position ?? 0) - (int) ($length / 3));
        return ($start > 0 ? '…' : '') . mb_substr($text, $start, $length) . (mb_strlen($text) > $start + $length ? '…' : '');
    }

    /**
     * NFC-normalises user input and strips control characters (except tab
     * and newlines) and invisible formatting characters often used for abuse.
     */
    public static function clean(string $text, bool $multiline = true): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }
        $text = Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // C0/C1 controls except \t and \n; bidi overrides; zero-width joiners at edges are handled by trim.
        $text = preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text) ?? $text;
        if (!$multiline) {
            $text = str_replace(["\n", "\t"], ' ', $text);
        }
        return $text;
    }
}
