<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Link;

use Inferno\Link\FetchedPage;
use Inferno\Link\PageSummary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageSummaryTest extends TestCase
{
    private function summary(string $html, string $type = 'text/html; charset=utf-8', string $url = 'https://example.com/news/article'): ?PageSummary
    {
        return PageSummary::of(new FetchedPage($url, $type, $html));
    }

    public function testReadsWhatAPageSaysForPreviews(): void
    {
        $summary = $this->summary(<<<'HTML'
            <!doctype html><html><head>
            <title>Bread — The Baking Site</title>
            <meta name="description" content="For search engines.">
            <meta property="og:title" content="How to bake   bread">
            <meta property="og:description" content="Flour, water &amp; salt.">
            <meta property="og:image" content="/pictures/bread.jpg">
            </head><body><meta property="og:title" content="Another one"></body></html>
            HTML);
        self::assertNotNull($summary);
        self::assertSame('How to bake bread', $summary->title);
        self::assertSame('Flour, water & salt.', $summary->description);
        self::assertSame('https://example.com/pictures/bread.jpg', $summary->image);
    }

    public function testFallsBackToWhatEveryPageHas(): void
    {
        $summary = $this->summary('<title>  Plain
            page </title><meta name="description" content="Just a page.">');
        self::assertNotNull($summary);
        self::assertSame(['Plain page', 'Just a page.', null], [$summary->title, $summary->description, $summary->image]);

        $summary = $this->summary('<title>x</title><meta name="twitter:title" content="Short"><meta name="twitter:image" content="//img.example.com/a.png">');
        self::assertNotNull($summary);
        self::assertSame(['Short', '', 'https://img.example.com/a.png'], [$summary->title, $summary->description, $summary->image]);

        self::assertNull($this->summary('<p>No title anywhere</p>'));
        self::assertNull($this->summary(''));
    }

    public function testMarkupAndDirectionTricksStayText(): void
    {
        $summary = $this->summary("<title>&lt;script&gt;alert(1)&lt;/script&gt; \u{202E}desrever\u{202C}\u{0007}</title>");
        self::assertSame('<script>alert(1)</script> desrever', $summary?->title);
    }

    public function testLongTextsAreCut(): void
    {
        $summary = $this->summary('<title>' . str_repeat('word ', 100) . '</title><meta name="description" content="' . str_repeat('ä', 1000) . '">');
        self::assertNotNull($summary);
        self::assertLessThanOrEqual(PageSummary::TITLE_LENGTH, mb_strlen($summary->title));
        self::assertStringEndsWith('…', $summary->title);
        self::assertLessThanOrEqual(PageSummary::DESCRIPTION_LENGTH, mb_strlen($summary->description));
    }

    public function testPagesDecideWhatMayBeQuoted(): void
    {
        $page = '<title>News</title><meta name="description" content="The story."><meta property="og:image" content="https://example.com/a.jpg">';
        $summary = $this->summary($page . '<meta name="robots" content="index, NoSnippet">');
        self::assertSame(['News', '', 'https://example.com/a.jpg'], [$summary?->title, $summary?->description, $summary?->image]);
        $summary = $this->summary($page . '<meta name="robots" content="max-snippet:0, noimageindex">');
        self::assertSame(['News', '', null], [$summary?->title, $summary?->description, $summary?->image]);
        $summary = $this->summary($page . '<meta name="robots" content="max-snippet:20">');
        self::assertSame('The story.', $summary?->description);
    }

    #[DataProvider('images')]
    public function testOnlyWebAddressesArePictures(string $address, ?string $expected): void
    {
        self::assertSame($expected, $this->summary('<title>x</title><meta property="og:image" content="' . $address . '">')?->image);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function images(): iterable
    {
        yield 'script' => ['javascript:alert(1)', null];
        yield 'data' => ['data:image/png;base64,AAAA', null];
        yield 'with a password' => ['https://me:secret@example.com/a.png', null];
        yield 'beside the page' => ['a.png', 'https://example.com/news/a.png'];
        yield 'endless' => ['https://example.com/' . str_repeat('a', 3000), null];
    }

    public function testCharacterSets(): void
    {
        self::assertSame('Grüße', $this->summary("<title>Gr\xFC\xDFe</title>", 'text/html; charset=ISO-8859-1')?->title);
        self::assertSame('Grüße', $this->summary("<meta charset=\"iso-8859-1\"><title>Gr\xFC\xDFe</title>", 'text/html')?->title);
        // One that nobody knows counts for nothing.
        self::assertSame('Grüße', $this->summary('<meta charset="utf-8"><title>Grüße</title>', 'text/html; charset=klingon')?->title);
    }
}
