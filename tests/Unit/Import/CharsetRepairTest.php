<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\CharsetRepair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CharsetRepairTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function sets(): iterable
    {
        yield 'Cyrillic' => ['windows-1251', 'Привет, как дела?'];
        yield 'Arabic' => ['windows-1256', 'مرحبا بكم'];
        yield 'Turkish' => ['ISO-8859-9', 'Şimdi değil'];
        yield 'Polish' => ['iso-8859-2', 'Zażółć gęślą jaźń'];
        yield 'UTF-8' => ['UTF-8', 'Grüße – 日本語 🙂'];
    }

    #[DataProvider('sets')]
    public function testReadsAgainWhatTheDatabaseTookForWesternEuropean(string $charset, string $text): void
    {
        $bytes = strtolower($charset) === 'utf-8' ? $text : (string) iconv('UTF-8', $charset, $text);
        // As MySQL's latin1 reads the bytes.
        $broken = implode('', array_map(
            static fn (string $byte): string => in_array(ord($byte), [0x81, 0x8D, 0x8F, 0x90, 0x9D], true) ? (string) mb_chr(ord($byte)) : (string) iconv('WINDOWS-1252', 'UTF-8', $byte),
            str_split($bytes),
        ));
        self::assertNotSame($text, $broken);
        $repair = CharsetRepair::for($charset, ['Only ASCII', $broken]);
        self::assertNotNull($repair);
        self::assertSame(['title' => $text, 'id' => 5, 'plain' => 'plain', 'none' => null], $repair->row(['title' => $broken, 'id' => 5, 'plain' => 'plain', 'none' => null]));
    }

    public function testLeavesWhatTheDatabaseReadsRight(): void
    {
        self::assertNull(CharsetRepair::for('windows-1251', ['Привет', 'Café']));
        self::assertNull(CharsetRepair::for('UTF-8', ['Grüße', 'ASCII']));
        self::assertNull(CharsetRepair::for('ISO-8859-1', ['Grüße']));
        self::assertNull(CharsetRepair::for('no-such-set', ['Grüße']));
        // Nothing to go by.
        self::assertNull(CharsetRepair::for('windows-1251', ['ASCII']));
    }
}
