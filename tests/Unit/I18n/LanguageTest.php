<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\I18n;

use Inferno\I18n\Language;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LanguageTest extends TestCase
{
    #[DataProvider('languages')]
    public function testSaysHowALanguageIsWritten(string $locale, string $tag, string $direction): void
    {
        self::assertSame($tag, Language::tag($locale));
        self::assertSame($direction, Language::direction($locale));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function languages(): iterable
    {
        yield 'German' => ['de', 'de', 'ltr'];
        yield 'Brazilian Portuguese' => ['pt_BR', 'pt-BR', 'ltr'];
        yield 'Arabic' => ['ar', 'ar', 'rtl'];
        yield 'Hebrew' => ['he_IL', 'he-IL', 'rtl'];
        yield 'Persian' => ['fa', 'fa', 'rtl'];
        yield 'Azerbaijani in Latin letters' => ['az', 'az', 'ltr'];
        yield 'Azerbaijani in Arabic letters' => ['az_Arab', 'az-Arab', 'rtl'];
    }

    #[DataProvider('names')]
    public function testANameIsAUnitOfItsOwnOnlyWhereItRunsAgainstTheSentence(string $locale, string $name, bool $isolated): void
    {
        self::assertSame($isolated ? "\u{2068}{$name}\u{2069}" : $name, Language::isolate($locale, $name));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function names(): iterable
    {
        yield 'a Latin name in English' => ['en', 'Mira Okafor', false];
        yield 'a Greek name in English' => ['en', 'Ελένη', false];
        yield 'a Hebrew name in English' => ['en', 'נועה (2)', true];
        yield 'an Arabic name in German' => ['de', 'ليلى', true];
        yield 'a mixed title in German' => ['de', 'C++ für שלום', true];
        yield 'an Arabic name in Arabic' => ['ar', 'ليلى', false];
        yield 'a Latin name in Arabic' => ['ar', 'Mira', true];
        yield 'a number in Arabic' => ['ar', '12:30', false];
        yield 'an address in Arabic' => ['ar', 'https://example.com/threads/1', false];
        yield 'nothing' => ['ar', '', false];
        yield 'broken bytes stay as they are' => ['en', "\xFF\xFE", false];
    }
}
