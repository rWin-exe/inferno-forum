<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Support;

use Inferno\Support\Value;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Values from decoded JSON, sessions, caches and configuration: what can
 * stand for the type is taken, anything else gives the default.
 */
final class ValueTest extends TestCase
{
    public function testWholeNumbers(): void
    {
        self::assertSame(42, Value::int(42));
        self::assertSame(42, Value::int('42'));
        self::assertSame(-7, Value::int(' -7'));
        self::assertSame(3, Value::int(3.9));
        self::assertSame(1, Value::int(true));
        self::assertSame(0, Value::int(false));
        self::assertSame(5, Value::int(null, 5));
        self::assertSame(5, Value::int('12abc', 5));
        self::assertSame(5, Value::int([1], 5));
        self::assertSame(5, Value::int(INF, 5));
        self::assertSame(5, Value::int(new stdClass(), 5));
    }

    public function testDecimals(): void
    {
        self::assertSame(1.5, Value::float(1.5));
        self::assertSame(2.0, Value::float(2));
        self::assertSame(0.25, Value::float('0.25'));
        self::assertSame(1.0, Value::float('one', 1.0));
        self::assertSame(1.0, Value::float(null, 1.0));
    }

    public function testText(): void
    {
        self::assertSame('abc', Value::string('abc'));
        self::assertSame('42', Value::string(42));
        self::assertSame('1.5', Value::string(1.5));
        self::assertSame('1', Value::string(true));
        self::assertSame('', Value::string(false));
        self::assertSame('none', Value::string(null, 'none'));
        self::assertSame('none', Value::string(['a'], 'none'));
        self::assertSame('stringable', Value::string(new class () {
            public function __toString(): string
            {
                return 'stringable';
            }
        }));
        self::assertNull(Value::nonEmptyString(''));
        self::assertNull(Value::nonEmptyString(null));
        self::assertSame('x', Value::nonEmptyString('x'));
    }

    public function testBooleans(): void
    {
        self::assertTrue(Value::bool(true));
        self::assertTrue(Value::bool(1));
        self::assertTrue(Value::bool('yes'));
        self::assertTrue(Value::bool('on'));
        self::assertFalse(Value::bool('false'));
        self::assertFalse(Value::bool('0'));
        self::assertFalse(Value::bool(''));
        self::assertFalse(Value::bool(0));
        self::assertFalse(Value::bool(0.0));
        self::assertTrue(Value::bool('maybe', true));
        self::assertTrue(Value::bool(null, true));
        self::assertFalse(Value::bool([true]));
    }

    public function testArraysMapsAndLists(): void
    {
        self::assertSame([1, 'a' => 2], Value::array([1, 'a' => 2]));
        self::assertSame([], Value::array('text'));
        self::assertSame(['a' => 2], Value::map([1, 'a' => 2]));
        self::assertSame([], Value::map(null));
        self::assertSame([1, 2], Value::list(['x' => 1, 'y' => 2]));
        self::assertSame([], Value::list(7));
    }

    public function testListsOfNumbersAndTexts(): void
    {
        self::assertSame([1, 2, -3], Value::ints([1, '2', '-3', '4.5', 'x', null, true, [5]]));
        self::assertSame([], Value::ints('1,2'));
        self::assertSame(['a', '2', '1.5'], Value::strings(['a', 2, 1.5, null, true, ['b']]));
    }

    public function testMaps(): void
    {
        self::assertSame([3 => 5, 4 => -1], Value::intMap([3 => 5, 4 => '-1', 5 => 'x', 'name' => 6]));
        self::assertSame(['page' => 2, 'id' => 7], Value::namedInts(['page' => 2, 'id' => '7', 'slug' => 'abc', 3 => 4]));
        self::assertSame(['Accept' => 'text/html', 'X-Count' => '3'], Value::stringMap(['Accept' => 'text/html', 'X-Count' => 3, 'X-List' => ['a'], 0 => 'b']));
    }
}
