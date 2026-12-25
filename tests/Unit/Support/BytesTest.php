<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Support;

use Inferno\Support\Bytes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RangeException;
use UnexpectedValueException;

final class BytesTest extends TestCase
{
    public function testWritesSingleBytes(): void
    {
        self::assertSame("\x00", Bytes::byte(0));
        self::assertSame("\x7F", Bytes::byte(127));
        self::assertSame("\xFF", Bytes::byte(255));
    }

    /** @return iterable<string, array{int}> */
    public static function outOfRange(): iterable
    {
        yield 'negative' => [-1];
        yield 'one too many' => [256];
        yield 'a length' => [70_000];
    }

    #[DataProvider('outOfRange')]
    public function testRefusesValuesThatDoNotFitInAByte(int $value): void
    {
        // chr() would silently wrap these around (chr(256) is "\0").
        $this->expectException(RangeException::class);
        Bytes::byte($value);
    }

    public function testReadsBigEndianNumbers(): void
    {
        self::assertSame(0x0102, Bytes::unsigned('n', "\x01\x02"));
        self::assertSame(0x01020304, Bytes::unsigned('N', "\x01\x02\x03\x04"));
        self::assertSame(0xFFFFFFFF, Bytes::unsigned('N', "\xFF\xFF\xFF\xFF"));
        self::assertSame(0x0102030405060708, Bytes::unsigned('J', "\x01\x02\x03\x04\x05\x06\x07\x08"));
        // Only the first bytes count.
        self::assertSame(1, Bytes::unsigned('n', "\x00\x01\xFF"));
        // From 2^63 on, eight bytes do not fit in a PHP integer.
        self::assertLessThan(0, Bytes::unsigned('J', "\x80\x00\x00\x00\x00\x00\x00\x00"));
    }

    public function testRefusesTooFewBytes(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage("needs 4 bytes");
        Bytes::unsigned('N', "\x01\x02\x03");
    }

    public function testRefusesOtherFormats(): void
    {
        $this->expectException(UnexpectedValueException::class);
        Bytes::unsigned('V', "\x01\x02\x03\x04");
    }
}
