<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Forum;

use Inferno\Formatter\FormatOptions;
use Inferno\Formatter\Formatter;
use Inferno\Formatter\PlainText;
use Inferno\Forum\ArticleText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArticleTextTest extends TestCase
{
    public function testHeadingsMoveBelowTheTitleAndAreListed(): void
    {
        $article = ArticleText::withContents(self::html("Start.\n\n## Über **uns**\n\n### Mehr\n\nText\n\n## Über uns\n\n##### Fein"));
        self::assertSame([
            ['id' => 'section-uber-uns', 'depth' => 1, 'text' => 'Über uns'],
            ['id' => 'section-mehr', 'depth' => 2, 'text' => 'Mehr'],
            ['id' => 'section-uber-uns-2', 'depth' => 1, 'text' => 'Über uns'],
        ], array_slice($article['contents'], 0, 3));
        self::assertStringContainsString('<h2 id="section-uber-uns" data-level="2">Über <strong>uns</strong></h2>', $article['html']);
        self::assertStringContainsString('<h3 id="section-mehr" data-level="3">Mehr</h3>', $article['html']);
        // The text itself is what it was.
        self::assertSame(PlainText::forSearch(self::html("Start.\n\n## Über **uns**\n\n### Mehr\n\nText\n\n## Über uns\n\n##### Fein")), PlainText::forSearch($article['html']));
    }

    public function testAFewHeadingsNeedNoOverview(): void
    {
        $article = ArticleText::withContents(self::html("# One\n\nText\n\n# Two"));
        self::assertSame([], $article['contents']);
        self::assertStringContainsString('<h2 id="section-two" data-level="1">Two</h2>', $article['html']);
        self::assertSame(['html' => '<p>Nothing here.</p>', 'contents' => []], ArticleText::withContents('<p>Nothing here.</p>'));
    }

    public function testQuotedHiddenAndWrittenOutHeadingsAreLeftAlone(): void
    {
        $html = self::html("> # Theirs\n>\n> > # Older\n>\n> # Still theirs\n\n[spoiler=The end]\n# Hidden\n[/spoiler]\n\n```html\n<h3>Code</h3>\n```\n\n# A\n\n# B\n\n# C");
        self::assertSame(['A', 'B', 'C'], array_column(ArticleText::withContents($html)['contents'], 'text'));
        self::assertStringContainsString('<h3>Theirs</h3>', ArticleText::withContents($html)['html']);
    }

    public function testHeadingsWithoutLettersGetAddressesToo(): void
    {
        $contents = ArticleText::withContents(self::html("# 你好\n\n# !!!\n\n# <b>x</b> & \"y\""))['contents'];
        self::assertCount(3, $contents);
        self::assertCount(3, array_unique(array_column($contents, 'id')));
        foreach ($contents as $heading) {
            self::assertMatchesRegularExpression('/^section-[a-z0-9-]+$/', $heading['id']);
        }
        self::assertSame('<b>x</b> & "y"', $contents[2]['text']);
    }

    #[DataProvider('texts')]
    public function testCountsWords(string $markdown, int $words): void
    {
        self::assertSame($words, ArticleText::words(self::html($markdown)));
    }

    /** @return iterable<string, array{string, int}> */
    public static function texts(): iterable
    {
        yield 'nothing' => ['', 0];
        yield 'marks are no words' => ['Well – yes, *that* is it … :+1:', 5];
        yield 'one word each' => ["Don't split mother-in-law or 3.5", 6];
        yield 'umlauts and accents' => ['Größe naïve déjà-vu', 3];
        yield 'written without spaces' => ['今日はとても良い天気です', 8];
        yield 'both' => ['PHP で書かれた forum', 5];
    }

    public function testTheOpeningTakesParagraphsOnly(): void
    {
        $html = self::html("# Title\n\nFirst **words**.\n\n- a list\n- of things\n\n> A quote\n\n```\ncode\n```\n\nThen ||a secret|| and more.\n\n| a | b |\n|---|---|\n| 1 | 2 |");
        self::assertSame('First words. Then … and more.', PlainText::opening($html, 200));
        self::assertSame('First words. Then…', PlainText::opening($html, 18));
        // Without a paragraph, whatever is there has to do.
        self::assertStringContainsString('a list', PlainText::opening(self::html("- a list\n- of things"), 200));
        self::assertSame('', PlainText::opening('', 200));
    }

    private static function html(string $markdown): string
    {
        return new Formatter()->format($markdown, new FormatOptions())->html;
    }
}
