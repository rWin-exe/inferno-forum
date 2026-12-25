<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\I18n;

use Inferno\I18n\LocaleNegotiator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocaleNegotiatorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function headers(): iterable
    {
        return [
            'exact' => ['de', 'de'],
            'region falls back to the language' => ['de-CH,de;q=0.9,en;q=0.8', 'de'],
            'region only' => ['de-AT', 'de'],
            'first installed in preference order' => ['fr-CH, fr;q=0.9, en;q=0.8, de;q=0.7, *;q=0.5', 'en'],
            'weights beat order' => ['en;q=0.5, de;q=0.8', 'de'],
            'equal weights keep the browser order' => ['en, de', 'en'],
            'equal weights keep the browser order (2)' => ['de, en', 'de'],
            'q=0 rules a language out' => ['de;q=0, en;q=0.1', 'en'],
            'nothing acceptable' => ['de;q=0', null],
            'not installed' => ['fr, it;q=0.9', null],
            'wildcard alone' => ['*', null],
            'empty' => ['', null],
            'case and underscores' => ['DE_de', 'de'],
            'whitespace' => ['  fr ;q=0.9 ,  de ; q=0.8 ', 'de'],
            'garbage is skipped' => ['<script>, ../../etc, de', 'de'],
            'malformed weight counts as 1' => ['en;q=high, de;q=0.9', 'en'],
            'weights above 1 are capped' => ['en;q=1.0, de;q=1.5', 'en'],
            'installed region code' => ['pt-BR, en;q=0.1', 'pt_BR'],
            'other region of an installed one' => ['pt-PT', null],
        ];
    }

    #[DataProvider('headers')]
    public function testPicksTheBestInstalledLanguage(string $header, ?string $expected): void
    {
        self::assertSame($expected, LocaleNegotiator::fromAcceptLanguage($header, ['de', 'en', 'pt_BR']));
    }

    public function testOverlongHeadersAreCut(): void
    {
        $header = str_repeat('xx-yy;q=0.1,', 200) . 'de';

        self::assertNull(LocaleNegotiator::fromAcceptLanguage($header, ['de', 'en']));
        self::assertSame('de', LocaleNegotiator::fromAcceptLanguage('de,' . $header, ['de', 'en']));
    }
}
