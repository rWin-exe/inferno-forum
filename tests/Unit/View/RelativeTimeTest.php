<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\View;

use DateTimeImmutable;
use DateTimeZone;
use Inferno\Tests\Support\UnitRuntime;
use Inferno\View\RelativeTime;
use Inferno\View\Runtime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RelativeTimeTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        UnitRuntime::boot(); // the translator RelativeTime uses
    }

    /**
     * "Now" is the Monday after the 2026 DST change in Berlin (29 March), so
     * "yesterday" was a 23-hour day.
     *
     * @return iterable<string, array{int, string, string}>
     */
    public static function cases(): iterable
    {
        return [
            'now' => [0, 'Just now', 'March 30, 2026 at 10:15 AM'],
            '59s' => [59, 'Just now', 'March 30, 2026 at 10:14 AM'],
            '1m' => [60, '1 minute ago', 'March 30, 2026 at 10:14 AM'],
            '59m' => [3599, '59 minutes ago', 'March 30, 2026 at 9:15 AM'],
            '1h' => [3600, '1 hour ago', 'March 30, 2026 at 9:15 AM'],
            '3h59' => [14399, '3 hours ago', 'March 30, 2026 at 6:15 AM'],
            '4h (today)' => [14400, 'Today at 6:15 AM', 'March 30, 2026 at 6:15 AM'],
            'midnight' => [36900, 'Today at 12:00 AM', 'March 30, 2026 at 12:00 AM'],
            'yesterday 23:59' => [36960, 'Yesterday at 11:59 PM', 'March 29, 2026 at 11:59 PM'],
            'yesterday 00:00 (DST day)' => [119700, 'Yesterday at 12:00 AM', 'March 29, 2026 at 12:00 AM'],
            '2 days' => [172800, 'Saturday at 9:15 AM', 'March 28, 2026 at 9:15 AM'],
            '6 days' => [518400, 'Tuesday at 9:15 AM', 'March 24, 2026 at 9:15 AM'],
            '7 days' => [604800, 'Mar 23', 'March 23, 2026 at 9:15 AM'],
            'same year' => [5184000, 'Jan 29', 'January 29, 2026 at 9:15 AM'],
            'last year' => [10368000, 'Nov 30, 2025', 'November 30, 2025 at 9:15 AM'],
        ];
    }

    #[DataProvider('cases')]
    public function testFormatsRelativeToNow(int $delta, string $relative, string $full): void
    {
        $zone = new DateTimeZone('Europe/Berlin');
        $now = new DateTimeImmutable('2026-03-30 10:15:00', $zone)->getTimestamp();

        self::assertSame($relative, self::spaces(RelativeTime::format($now - $delta, $now, $zone, 'en')));
        self::assertSame($full, self::spaces(RelativeTime::full($now - $delta, $zone, 'en')));
    }

    public function testDifferentNowValuesDoNotShareDayBoundaries(): void
    {
        $zone = new DateTimeZone('UTC');
        $morning = new DateTimeImmutable('2026-06-10 08:00:00', $zone)->getTimestamp();
        $post = $morning - 6 * 3600; // 02:00 the same day
        self::assertSame('Today at 2:00 AM', self::spaces(RelativeTime::format($post, $morning, $zone, 'en')));
        self::assertSame('Yesterday at 2:00 AM', self::spaces(RelativeTime::format($post, $morning + 86400, $zone, 'en')));
    }

    /**
     * @return iterable<string, array{int, string, string}>
     */
    public static function germanCases(): iterable
    {
        return [
            'now' => [0, 'Gerade eben', '30. März 2026 um 10:15'],
            '1m' => [60, 'vor 1 Minute', '30. März 2026 um 10:14'],
            '59m' => [3599, 'vor 59 Minuten', '30. März 2026 um 09:15'],
            '1h' => [3600, 'vor 1 Stunde', '30. März 2026 um 09:15'],
            '3h59' => [14399, 'vor 3 Stunden', '30. März 2026 um 06:15'],
            '4h (today)' => [14400, 'Heute um 06:15', '30. März 2026 um 06:15'],
            'yesterday 23:59' => [36960, 'Gestern um 23:59', '29. März 2026 um 23:59'],
            '2 days' => [172800, 'Samstag um 09:15', '28. März 2026 um 09:15'],
            '7 days' => [604800, '23. März', '23. März 2026 um 09:15'],
            'same year' => [5184000, '29. Jan.', '29. Januar 2026 um 09:15'],
            'last year' => [10368000, '30. Nov. 2025', '30. November 2025 um 09:15'],
        ];
    }

    #[DataProvider('germanCases')]
    public function testFormatsInGerman(int $delta, string $relative, string $full): void
    {
        $zone = new DateTimeZone('Europe/Berlin');
        $now = new DateTimeImmutable('2026-03-30 10:15:00', $zone)->getTimestamp();
        $translator = Runtime::translator();
        $translator->setLocale('de');
        try {
            self::assertSame($relative, self::spaces(RelativeTime::format($now - $delta, $now, $zone, 'de')));
            self::assertSame($full, self::spaces(RelativeTime::full($now - $delta, $zone, 'de')));
        } finally {
            $translator->setLocale('en');
        }
    }

    public function testCompactNumbersFollowTheLanguage(): void
    {
        $translator = Runtime::translator();
        $expected = [
            'en' => ['950', '15.3K', '123K', '2.1M', '3.4B', '-15.3K'],
            'de' => ['950', '15,3 Tsd.', '123 Tsd.', '2,1 Mio.', '3,4 Mrd.', '-15,3 Tsd.'],
        ];
        try {
            foreach ($expected as $locale => $outputs) {
                $translator->setLocale($locale);
                $actual = array_map(\Inferno\View\compact_number(...), [950, 15_300, 123_456, 2_100_000, 3_400_000_000, -15_300]);
                self::assertSame($outputs, array_map(self::spaces(...), $actual), $locale);
            }
        } finally {
            $translator->setLocale('en');
        }
    }

    /** ICU versions differ in the space before AM/PM (U+202F vs U+0020). */
    private static function spaces(string $text): string
    {
        return str_replace(["\u{202F}", "\u{00A0}"], ' ', $text);
    }
}
