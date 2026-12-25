<?php

declare(strict_types=1);

namespace Inferno\View;

use DateTimeZone;
use Inferno\Cache\Cache;
use Inferno\Support\Value;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use NumberFormatter;

/**
 * ICU formatters, each made once per process: building one costs far more
 * than using it.
 *
 * @internal for the view helpers
 */
final class IntlFormatters
{
    /** @var array<string, IntlDateFormatter> */
    private static array $dates = [];

    /** @var array<string, NumberFormatter> */
    private static array $numbers = [];

    /** @var array<string, array<string, string>> locale => skeleton => pattern */
    private static array $patterns = [];

    /**
     * Dates in the locale's own arrangement of the fields a skeleton such
     * as "dMMMM" names (day and month name), or in $fallback.
     */
    public static function skeleton(string $locale, string $skeleton, string $fallback, DateTimeZone $zone): IntlDateFormatter
    {
        return self::$dates["{$locale}|{$skeleton}|{$zone->getName()}"] ??= new IntlDateFormatter(
            $locale,
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            $zone,
            null,
            self::arrangement($locale, $skeleton) ?: $fallback,
        );
    }

    /**
     * The pattern a locale arranges a skeleton's fields in ("" if it knows
     * none). Working one out takes ICU longer than writing all the dates of a
     * page, so those in use are kept.
     */
    private static function arrangement(string $locale, string $skeleton): string
    {
        $cache = Runtime::container()->get(Cache::class);
        $key = 'date_patterns.' . INTL_ICU_DATA_VERSION . '.' . $locale;
        self::$patterns[$locale] ??= Value::stringMap($cache->get($key));
        if (!isset(self::$patterns[$locale][$skeleton])) {
            self::$patterns[$locale][$skeleton] = new IntlDatePatternGenerator($locale)->getBestPattern($skeleton) ?: '';
            $cache->set($key, self::$patterns[$locale]);
        }
        return self::$patterns[$locale][$skeleton];
    }

    /** Dates in a fixed ICU pattern, such as "LLLL" for the name of the month on its own. */
    public static function pattern(string $locale, string $pattern, DateTimeZone $zone): IntlDateFormatter
    {
        return self::$dates["{$locale}|={$pattern}|{$zone->getName()}"] ??= new IntlDateFormatter(
            $locale,
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            $zone,
            null,
            $pattern,
        );
    }

    public static function number(string $locale, int $decimals): NumberFormatter
    {
        if (!isset(self::$numbers[$locale . '|' . $decimals])) {
            $formatter = new NumberFormatter($locale, NumberFormatter::DECIMAL);
            $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
            self::$numbers[$locale . '|' . $decimals] = $formatter;
        }
        return self::$numbers[$locale . '|' . $decimals];
    }

    /** Numbers with exactly so many decimal places, and with or without separated thousands. */
    public static function exact(string $locale, int $decimals, bool $grouped): NumberFormatter
    {
        $key = $locale . '|=' . $decimals . '|' . (int) $grouped;
        if (!isset(self::$numbers[$key])) {
            $formatter = new NumberFormatter($locale, NumberFormatter::DECIMAL);
            $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, $decimals);
            $formatter->setAttribute(NumberFormatter::GROUPING_USED, (int) $grouped);
            self::$numbers[$key] = $formatter;
        }
        return self::$numbers[$key];
    }
}
