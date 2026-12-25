<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Support;

use Inferno\Support\TimeZones;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimeZonesTest extends TestCase
{
    #[DataProvider('names')]
    public function testNamesLeadToTheZoneInUseToday(string $name, ?string $expected): void
    {
        self::assertSame($expected, TimeZones::known($name));
    }

    /**
     * @return iterable<array{string, ?string}>
     */
    public static function names(): iterable
    {
        yield ['Europe/Berlin', 'Europe/Berlin'];
        yield ['UTC', 'UTC'];
        yield ['Etc/UTC', 'UTC'];
        // Names browsers and older forums still use.
        yield ['Asia/Calcutta', 'Asia/Kolkata'];
        yield ['America/Buenos_Aires', 'America/Argentina/Buenos_Aires'];
        yield ['US/Eastern', 'America/New_York'];
        // Nothing anybody lives by.
        yield ['', null];
        yield ['Mars/Olympus_Mons', null];
        yield ['+05:30', null];
        yield ["Europe/Berlin'; --", null];
        yield [str_repeat('Europe/Berlin', 50), null];
    }

    public function testEveryZoneIsOfferedWithAReadableLabel(): void
    {
        $options = TimeZones::options();
        self::assertSame(TimeZones::names(), array_keys($options));
        self::assertSame('America/New York', $options['America/New_York']);
    }
}
