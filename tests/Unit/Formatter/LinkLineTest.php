<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use Inferno\Formatter\FormatOptions;
use Inferno\Formatter\Formatter;
use PHPUnit\Framework\Attributes\DataProvider;

/** Which links are marked for a card: addresses on a line of their own. */
final class LinkLineTest extends FormatterTestCase
{
    #[DataProvider('lines')]
    public function testMarksLinesThatAreNothingButAnAddress(string $source, int $marked): void
    {
        $html = new Formatter()->format($source, new FormatOptions())->html;
        self::assertSame($marked, substr_count($html, '<p data-link-card><a href="'), $html);
        self::assertSame($marked, substr_count($html, 'data-link-card'), $html);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function lines(): iterable
    {
        yield 'alone' => ['https://example.com/a', 1];
        yield 'without a scheme' => ['www.example.com', 1];
        yield 'between paragraphs' => ["Look:\n\nhttps://example.com/a\n\nNice, isn't it?", 1];
        yield 'two of them' => ["https://example.com/a\n\nhttps://example.com/b", 2];
        yield 'inside a spoiler' => ["[spoiler=\"Ending\"]\nhttps://example.com/a\n[/spoiler]", 1];
        yield 'in a sentence' => ['See https://example.com/a for more', 0];
        yield 'two in one paragraph' => ["https://example.com/a\nhttps://example.com/b", 2];
        yield 'two on one line' => ['https://example.com/a https://example.com/b', 0];
        yield 'below a line of text' => ["Look:\nhttps://example.com/a\nNice, isn't it?", 1];
        yield 'at the end of a line' => ["Look: https://example.com/a\nNice, isn't it?", 0];
        yield 'on a line in angle brackets' => ["Look:\n<https://example.com/a>", 0];
        yield 'on a line of a quoted paragraph' => ["> Look:\n> https://example.com/a", 0];
        yield 'in angle brackets' => ['<https://example.com/a>', 0];
        yield 'with a text of its own' => ['[Example](https://example.com/a)', 0];
        yield 'emphasised' => ['**https://example.com/a**', 0];
        yield 'quoted' => ["[quote=\"Bob\"]\nhttps://example.com/a\n[/quote]", 0];
        yield 'in a block quote' => ['> https://example.com/a', 0];
        yield 'in a list' => ["- https://example.com/a\n- https://example.com/b", 0];
        yield 'in a loose list' => ["- https://example.com/a\n\n- https://example.com/b", 0];
        yield 'after a list' => ["- one\n\nhttps://example.com/a", 1];
        yield 'an e-mail address' => ['me@example.com', 0];
        yield 'code' => ['`https://example.com/a`', 0];
        yield 'a heading' => ['# https://example.com/a', 0];
    }

    public function testTheTextAroundALineKeepsItsParagraphs(): void
    {
        $html = new Formatter()->format("Look **here**:\nand there\nhttps://example.com/a\nNice & <easy>\nisn't it?", new FormatOptions())->html;
        self::assertSame(
            "<p>Look <strong>here</strong>:<br>and there</p>\n"
            . '<p data-link-card><a href="https://example.com/a" rel="nofollow ugc noopener">https://example.com/a</a></p>' . "\n"
            . '<p>Nice &amp; &lt;easy&gt;<br>isn&apos;t it?</p>',
            $html,
        );
    }

    public function testShortTextsHaveNoCards(): void
    {
        $html = new Formatter()->format('https://example.com/a', new FormatOptions(inline: true))->html;
        self::assertStringNotContainsString('data-link-card', $html);
    }
}
