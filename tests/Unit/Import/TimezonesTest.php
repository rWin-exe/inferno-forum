<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\Timezones;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimezonesTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function offsets(): iterable
    {
        yield 'whole hours' => ['1', 'Europe/Berlin'];
        yield 'with a sign' => ['+9', 'Asia/Tokyo'];
        yield 'phpBB 3.0 decimals' => ['-5.00', 'America/New_York'];
        yield 'half hours' => ['-3.5', 'America/St_Johns'];
        yield 'three quarters' => ['5.75', 'Asia/Kathmandu'];
        yield 'zero' => ['0', 'Europe/London'];
        yield 'negative zero' => ['-0', 'Europe/London'];
        yield 'a zone stays' => ['America/Toronto', 'America/Toronto'];
        yield 'a zone by its old name' => ['America/Buenos_Aires', 'America/Argentina/Buenos_Aires'];
        yield 'where no one lives' => ['-12', ''];
        yield 'not an offset' => ['Mars/Olympus', ''];
        yield 'nothing' => ['', ''];
    }

    #[DataProvider('offsets')]
    public function testOffsetsBecomeTheZoneOfAPlaceThere(string $offset, string $zone): void
    {
        self::assertSame($zone, Timezones::fromOffset($offset));
    }

    public function testEveryZoneIsOneMembersCanChoose(): void
    {
        foreach (['-11', '-10', '-9.5', '-9', '-8', '-7', '-6', '-5', '-4.5', '-4', '-3.5', '-3', '-2', '-1', '0', '1', '2', '3', '3.5', '4', '4.5', '5', '5.5',
            '5.75', '6', '6.5', '7', '8', '8.5', '8.75', '9', '9.5', '10', '10.5', '11', '11.5', '12', '12.75', '13', '14'] as $offset) {
            self::assertContains(Timezones::fromOffset($offset), \DateTimeZone::listIdentifiers(), $offset);
            self::assertNotSame('UTC', Timezones::fromOffset($offset), $offset);
        }
    }
}
