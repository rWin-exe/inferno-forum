<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\SerializedArray;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SerializedArrayTest extends TestCase
{
    public function testReadsArraysInArrays(): void
    {
        $log = [
            1234 => ['author' => 5, 'reason' => 'It\'s "fixed"; {really} ♥'],
            1240 => ['author' => 0, 'reason' => ''],
            'other' => [true, false, null, 1.5, -3, [[]]],
        ];
        self::assertSame($log, SerializedArray::nested(serialize($log)));
        self::assertSame([], SerializedArray::nested(serialize([])));
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        yield 'nothing' => [''];
        yield 'text' => ['s:3:"abc";'];
        yield 'JSON' => ['{"a":1}'];
        yield 'an object' => [serialize(['a' => 1, 'b' => new \ArrayObject([1])])];
        yield 'an enum' => [serialize([\Inferno\User\SystemGroup::Guest])];
        yield 'a length that is wrong, as after replacing an address in a dump' => ['a:1:{s:1:"a";s:20:"https://new.example";}'];
        yield 'too short' => ['a:2:{i:0;i:1;}'];
        yield 'cut off' => ['a:1:{i:0;a:1:{i:0;'];
        yield 'an array as a key' => ['a:1:{a:0:{}i:1;}'];
        yield 'too deep' => [str_repeat('a:1:{i:0;', 60) . 'N;' . str_repeat('}', 60)];
    }

    #[DataProvider('unreadable')]
    public function testReadsNothingOfWhatIsDamagedOrNoData(string $serialized): void
    {
        self::assertSame([], SerializedArray::nested($serialized));
    }

    /** A database that turned one byte for a letter into two did not change the lengths written before it. */
    public function testReadsLengthsThatCountCharacters(): void
    {
        self::assertSame(['cc' => [7 => 'Jürgen', 8 => 'Zoë']], SerializedArray::recoded('a:1:{s:2:"cc";a:2:{i:7;s:6:"Jürgen";i:8;s:3:"Zoë";}}'));
        self::assertSame([7 => 'Jürgen'], SerializedArray::recoded(serialize([7 => 'Jürgen'])));
        self::assertSame([], SerializedArray::nested('a:1:{i:7;s:6:"Jürgen";}'));
        self::assertSame([], SerializedArray::recoded('a:1:{i:7;s:9:"Jürgen";}'));
    }
}
