<?php

declare(strict_types=1);

namespace Inferno\View;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;

/**
 * Human-friendly timestamps ("5 minutes ago", "Yesterday at 9:41 PM").
 * The same thresholds are mirrored by the client-side updater.
 */
final class RelativeTime
{
    /** @var array<string, IntlDateFormatter> */
    private static array $formatters = [];

    /** @var array<string, array{today: int, yesterday: int, week: int, year: int}> day boundaries per "now|zone" */
    private static array $boundaries = [];

    public static function format(int $timestamp, int $now, DateTimeZone $zone, string $locale): string
    {
        $delta = $now - $timestamp;
        $tr = Runtime::translator();

        if ($delta < 60) {
            return $tr->get('time.just_now');
        }
        if ($delta < 3600) {
            return $tr->get('time.minutes_ago', ['count' => intdiv($delta, 60)]);
        }

        // Lists render dozens of timestamps: day boundaries are computed once per
        // (now, zone) and timestamps are compared and formatted as integers.
        $day = self::boundaries($now, $zone);
        $time = static fn (): string => (string) self::formatter($locale, $zone, IntlDateFormatter::NONE, IntlDateFormatter::SHORT)->format($timestamp);

        if ($timestamp >= $day['today']) {
            return $delta < 4 * 3600
                ? $tr->get('time.hours_ago', ['count' => intdiv($delta, 3600)])
                : $tr->get('time.today_at', ['time' => $time()]);
        }
        if ($timestamp >= $day['yesterday']) {
            return $tr->get('time.yesterday_at', ['time' => $time()]);
        }
        if ($timestamp >= $day['week']) {
            return $tr->get('time.weekday_at', ['day' => (string) IntlFormatters::skeleton($locale, 'EEEE', 'EEEE', $zone)->format($timestamp), 'time' => $time()]);
        }

        $skeleton = $timestamp >= $day['year'] ? 'MMM d' : 'MMM d, y';
        return IntlFormatters::skeleton($locale, $skeleton, $skeleton, $zone)->format($timestamp)
            ?: gmdate('Y-m-d', $timestamp);
    }

    /**
     * A time ahead ("in 20 minutes", "Tomorrow at 9:00 AM"); for a time
     * already past, the same as format().
     */
    public static function until(int $timestamp, int $now, DateTimeZone $zone, string $locale): string
    {
        $delta = $timestamp - $now;
        if ($delta <= 0) {
            return self::format($timestamp, $now, $zone, $locale);
        }
        $tr = Runtime::translator();
        if ($delta < 60) {
            return $tr->get('time.in_a_moment');
        }
        if ($delta < 3600) {
            return $tr->get('time.in_minutes', ['count' => (int) ceil($delta / 60)]);
        }
        if ($delta < 4 * 3600) {
            return $tr->get('time.in_hours', ['count' => (int) round($delta / 3600)]);
        }
        $today = new DateTimeImmutable('@' . $now)->setTimezone($zone)->setTime(0, 0);
        $time = (string) self::formatter($locale, $zone, IntlDateFormatter::NONE, IntlDateFormatter::SHORT)->format($timestamp);
        if ($timestamp < $today->modify('+1 day')->getTimestamp()) {
            return $tr->get('time.today_at', ['time' => $time]);
        }
        if ($timestamp < $today->modify('+2 days')->getTimestamp()) {
            return $tr->get('time.tomorrow_at', ['time' => $time]);
        }
        return self::full($timestamp, $zone, $locale);
    }

    public static function full(int $timestamp, DateTimeZone $zone, string $locale): string
    {
        return self::formatter($locale, $zone, IntlDateFormatter::LONG, IntlDateFormatter::SHORT)->format($timestamp)
            ?: gmdate(DATE_ATOM, $timestamp);
    }

    /**
     * @return array{today: int, yesterday: int, week: int, year: int} start timestamps in $zone
     */
    private static function boundaries(int $now, DateTimeZone $zone): array
    {
        $key = $now . '|' . $zone->getName();
        if (!isset(self::$boundaries[$key])) {
            if (count(self::$boundaries) > 16) {
                self::$boundaries = [];
            }
            // modify() works in local time, so DST days (23 or 25 hours) are handled.
            $today = new DateTimeImmutable('@' . $now)->setTimezone($zone)->setTime(0, 0);
            self::$boundaries[$key] = [
                'today' => $today->getTimestamp(),
                'yesterday' => $today->modify('-1 day')->getTimestamp(),
                'week' => $today->modify('-6 days')->getTimestamp(),
                'year' => $today->setDate((int) $today->format('Y'), 1, 1)->getTimestamp(),
            ];
        }
        return self::$boundaries[$key];
    }

    public static function formatter(string $locale, DateTimeZone $zone, int $dateType, int $timeType): IntlDateFormatter
    {
        $key = "{$locale}|{$zone->getName()}|{$dateType}|{$timeType}";
        return self::$formatters[$key] ??= new IntlDateFormatter($locale, $dateType, $timeType, $zone);
    }
}
