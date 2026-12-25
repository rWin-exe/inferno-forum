<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use Inferno\Formatter\Internal\BlockParser;

require_once __DIR__ . '/FormatterTestCase.php';

final class BlockSyntaxTest extends FormatterTestCase
{
    public function testParagraphsAndLineBreaks(): void
    {
        $html = $this->html("first line\nsecond line\n\nnew paragraph");
        self::assertSame("<p>first line<br>second line</p>\n<p>new paragraph</p>", $html);
        $this->assertSafeHtml($html);
    }

    public function testWhitespaceOnlyInputProducesNothing(): void
    {
        self::assertSame('', $this->html(" \n\t\n  "));
        self::assertSame('', $this->html(''));
    }

    public function testHeadingsAreDemotedAndClamped(): void
    {
        self::assertSame('<h3>One</h3>', $this->html('# One'));
        self::assertSame('<h4>Two</h4>', $this->html('## Two'));
        self::assertSame('<h5>Three</h5>', $this->html('### Three'));
        self::assertSame('<h5>Six</h5>', $this->html('###### Six'));
        self::assertSame('<h3>Closed</h3>', $this->html('# Closed ##'));
        self::assertSame('<h3>C# rocks</h3>', $this->html('# C# rocks'));
        self::assertSame('<p>#nospace</p>', $this->html('#nospace'));
        self::assertSame('<p>####### seven</p>', $this->html('####### seven'));
    }

    public function testHeadingInlineMarkup(): void
    {
        self::assertSame('<h4>A <em>b</em> c</h4>', $this->html('## A *b* c'));
    }

    public function testHorizontalRules(): void
    {
        foreach (['---', '***', '___', '- - -', '* * *'] as $rule) {
            self::assertSame('<hr>', $this->html($rule), $rule);
        }
        self::assertSame("<p>text</p>\n<hr>", $this->html("text\n---"));
        self::assertSame('<p>--</p>', $this->html('--'));
    }

    public function testFencedCodeBlocks(): void
    {
        $html = $this->html("```js\nconst a = '<b>';\n  indented\n```");
        self::assertSame("<pre tabindex=\"0\" dir=\"ltr\"><code class=\"language-js\" data-lang=\"js\"><span class=\"tok-k\">const</span> a = <span class=\"tok-s\">&apos;&lt;b&gt;&apos;</span>;\n  indented\n</code></pre>", $html);

        self::assertSame("<pre tabindex=\"0\" dir=\"ltr\"><code>a\n</code></pre>", $this->html("~~~\na\n~~~"));
        self::assertSame("<pre tabindex=\"0\" dir=\"ltr\"><code>no **markdown** @bob :fire:\n</code></pre>", $this->html("```\nno **markdown** @bob :fire:\n```"));
    }

    public function testCodeFenceLanguageIsRestricted(): void
    {
        self::assertSame("<pre tabindex=\"0\" dir=\"ltr\"><code>x\n</code></pre>", $this->html("```\"><script>\nx\n```"));
        self::assertSame("<pre tabindex=\"0\" dir=\"ltr\"><code class=\"language-c++\" data-lang=\"c++\">x\n</code></pre>", $this->html("```C++ extra words\nx\n```"));
    }

    public function testUnclosedFenceRunsToEnd(): void
    {
        self::assertSame("<p>a</p>\n<pre tabindex=\"0\" dir=\"ltr\"><code>b\n\nc\n</code></pre>", $this->html("a\n```\nb\n\nc"));
    }

    public function testLongerClosingFenceAndMismatchedFences(): void
    {
        self::assertSame("<pre tabindex=\"0\" dir=\"ltr\"><code>a\n```\nb\n</code></pre>", $this->html("````\na\n```\nb\n`````"));
        self::assertSame("<pre tabindex=\"0\" dir=\"ltr\"><code>~~~\n</code></pre>", $this->html("```\n~~~\n```"));
    }

    public function testBulletListsTightAndLoose(): void
    {
        self::assertSame("<ul dir=\"auto\">\n<li>a</li>\n<li>b</li>\n</ul>", $this->html("- a\n- b"));
        self::assertSame("<ul dir=\"auto\">\n<li><p>a</p></li>\n<li><p>b</p></li>\n</ul>", $this->html("- a\n\n- b"));
        self::assertSame("<ul dir=\"auto\">\n<li>star</li>\n</ul>\n<ul dir=\"auto\">\n<li>plus</li>\n</ul>", $this->html("* star\n+ plus"));
    }

    public function testOrderedListsAndStart(): void
    {
        self::assertSame("<ol dir=\"auto\">\n<li>a</li>\n<li>b</li>\n</ol>", $this->html("1. a\n2. b"));
        self::assertSame("<ol start=\"7\" dir=\"auto\">\n<li>seven</li>\n</ol>", $this->html('7) seven'));
        self::assertSame('<p>1234567890. too many digits</p>', $this->html('1234567890. too many digits'));
    }

    public function testOnlyListsStartingAtOneInterruptParagraphs(): void
    {
        self::assertSame('<p>The year<br>2025. was great</p>', $this->html("The year\n2025. was great"));
        self::assertSame("<p>Steps:</p>\n<ol dir=\"auto\">\n<li>go</li>\n</ol>", $this->html("Steps:\n1. go"));
        self::assertSame("<p>Items:</p>\n<ul dir=\"auto\">\n<li>x</li>\n</ul>", $this->html("Items:\n- x"));
    }

    public function testNestedLists(): void
    {
        $html = $this->html("- a\n  - b\n    - c\n- d");
        self::assertSame("<ul dir=\"auto\">\n<li>a\n<ul dir=\"auto\">\n<li>b\n<ul dir=\"auto\">\n<li>c</li>\n</ul></li>\n</ul></li>\n<li>d</li>\n</ul>", $html);
        $this->assertSafeHtml($html);
    }

    public function testListItemContinuation(): void
    {
        self::assertSame("<ul dir=\"auto\">\n<li>first<br>lazy</li>\n</ul>", $this->html("- first\nlazy"));
        self::assertSame("<ul dir=\"auto\">\n<li><p>para</p>\n<p>second para</p></li>\n</ul>", $this->html("- para\n\n  second para"));
        self::assertSame("<ul dir=\"auto\">\n<li>item</li>\n</ul>\n<p>after</p>", $this->html("- item\n\nafter"));
    }

    public function testTaskLists(): void
    {
        $html = $this->html("- [ ] todo\n- [x] done\n- [X] also done\n- [y] not a task");
        self::assertStringContainsString('<li class="task-item"><label><input type="checkbox" disabled> todo</label></li>', $html);
        self::assertStringContainsString('<li class="task-item"><label><input type="checkbox" disabled checked> done</label></li>', $html);
        self::assertStringContainsString('<label><input type="checkbox" disabled checked> also done</label>', $html);
        self::assertStringContainsString('<li>[y] not a task</li>', $html);
        $this->assertSafeHtml($html);
    }

    public function testTaskBoxesAreLabelledByTheirFirstLine(): void
    {
        // Loose items keep their paragraphs; only the first line names the box.
        self::assertSame(
            "<ul dir=\"auto\">\n<li class=\"task-item\"><p><label><input type=\"checkbox\" disabled checked> <strong>done</strong> item</label></p>\n<p>more</p></li>\n</ul>",
            $this->html("- [x] **done** item\n\n  more"),
        );
        self::assertSame(
            "<ul dir=\"auto\">\n<li class=\"task-item\"><label><input type=\"checkbox\" disabled> open</label>\n<ul dir=\"auto\">\n<li>nested</li>\n</ul></li>\n</ul>",
            $this->html("- [ ] open\n  - nested"),
        );
        $this->assertSafeHtml($this->html("- [x] **done** item\n\n  more\n- [ ] open\n  - nested"));
    }

    public function testBlockquotes(): void
    {
        self::assertSame("<blockquote dir=\"auto\">\n<p>a<br>b</p>\n</blockquote>", $this->html("> a\n> b"));
        self::assertSame("<blockquote dir=\"auto\">\n<p>a</p>\n<blockquote dir=\"auto\">\n<p>b</p>\n</blockquote>\n</blockquote>", $this->html("> a\n>> b"));
        // No lazy continuation: forum replies after a quote stay outside it.
        self::assertSame("<blockquote dir=\"auto\">\n<p>quoted</p>\n</blockquote>\n<p>my reply</p>", $this->html(">quoted\nmy reply"));
    }

    public function testBlockquoteDepthIsCapped(): void
    {
        $html = $this->html(str_repeat('>', 20) . ' deep');
        self::assertSame(BlockParser::MAX_DEPTH, substr_count($html, '<blockquote dir="auto">'));
        self::assertStringContainsString('&gt;&gt;', $html);
        $this->assertSafeHtml($html);
    }

    public function testTables(): void
    {
        $html = $this->html("| Name | Score | Note |\n|:-----|------:|:----:|\n| *Ann* | 10 | ok |\n| Bob | 7 |");
        self::assertSame(
            '<div class="table-wrap"><table class="md-table" dir="auto"><thead><tr><th class="align-left">Name</th><th class="align-right">Score</th>'
            . '<th class="align-center">Note</th></tr></thead><tbody><tr><td class="align-left"><em>Ann</em></td><td class="align-right">10</td>'
            . '<td class="align-center">ok</td></tr><tr><td class="align-left">Bob</td><td class="align-right">7</td><td class="align-center"></td></tr>'
            . '</tbody></table></div>',
            $html,
        );
        $this->assertSafeHtml($html);
    }

    public function testTableWithoutOuterPipesAndEscapedPipe(): void
    {
        $html = $this->html("a | b\n--- | ---\nx \\| y | z");
        self::assertStringContainsString('<td>x | y</td><td>z</td>', $html);
    }

    public function testInvalidTablesFallBackToParagraphs(): void
    {
        self::assertSame("<p>a | b<br>--- | --- | ---</p>", $this->html("a | b\n--- | --- | ---"));
        self::assertSame("<p>a | b<br>not | delimiter</p>", $this->html("a | b\nnot | delimiter"));
    }

    public function testTableEndsAtBlankLineOrPipelessLine(): void
    {
        $html = $this->html("| a |\n| - |\n| 1 |\nplain");
        self::assertStringEndsWith("</table></div>\n<p>plain</p>", $html);
    }

    public function testQuoteBlocks(): void
    {
        $html = $this->html("[quote=\"Alice Smith\" post=42]\nHello **there**\n[/quote]");
        self::assertSame(
            '<blockquote class="quote" dir="auto" data-post-id="42"><div class="quote__source"><a href="/posts/42" class="quote__link"><bdi>Alice Smith</bdi></a></div>'
            . '<div class="quote__body"><p>Hello <strong>there</strong></p></div></blockquote>',
            $html,
        );
        $this->assertSafeHtml($html);
    }

    public function testQuoteVariants(): void
    {
        self::assertSame('<blockquote class="quote" dir="auto"><div class="quote__body"><p>x</p></div></blockquote>', $this->html("[quote]\nx\n[/quote]"));
        self::assertSame(
            '<blockquote class="quote" dir="auto"><div class="quote__source"><bdi>Bob</bdi></div><div class="quote__body"><p>x</p></div></blockquote>',
            $this->html("[QUOTE=Bob]\nx\n[/QUOTE]"),
        );
        self::assertStringContainsString('data-post-id="3"', $this->html("[quote=Bob post=\"3\"]\nx\n[/quote]"));
    }

    public function testQuoteWithoutPostUrlClosureHasNoLink(): void
    {
        $html = $this->html("[quote=\"Al\" post=4]\nx\n[/quote]", new \Inferno\Formatter\FormatOptions());
        self::assertStringContainsString('<div class="quote__source"><bdi>Al</bdi></div>', $html);
    }

    public function testNestedQuotesAndSpoilers(): void
    {
        $html = $this->html("[quote=A post=1]\n[spoiler=Inner]\n[quote=B post=2]\ndeep\n[/quote]\n[/spoiler]\n[/quote]");
        self::assertSame(2, substr_count($html, '<blockquote class="quote" dir="auto"'));
        self::assertStringContainsString('<details class="spoiler" dir="auto"><summary>Inner</summary>', $html);
        $this->assertSafeHtml($html);
    }

    public function testUnmatchedTagsAreText(): void
    {
        self::assertSame('<p>[quote]<br>never closed</p>', $this->html("[quote]\nnever closed"));
        self::assertSame('<p>[/quote]</p>', $this->html('[/quote]'));
        self::assertSame('<p>[quote] inline [/quote]</p>', $this->html('[quote] inline [/quote]'));
    }

    public function testOverlappingTagsDoNotCrossNest(): void
    {
        $html = $this->html("[quote]\n[spoiler]\na\n[/quote]\nb\n[/spoiler]");
        $this->assertSafeHtml($html);
        self::assertStringContainsString('<blockquote class="quote" dir="auto">', $html);
        self::assertStringContainsString('[spoiler]', $html);
    }

    public function testTagsInsideCodeFencesAreIgnored(): void
    {
        $html = $this->html("```\n[quote]\n```\ntext\n[/quote]");
        self::assertStringContainsString("<pre tabindex=\"0\" dir=\"ltr\"><code>[quote]\n</code></pre>", $html);
        self::assertStringContainsString('<p>text<br>[/quote]</p>', $html);
    }

    public function testQuoteNestingIsCapped(): void
    {
        $source = str_repeat("[quote]\n", 10) . 'core' . str_repeat("\n[/quote]", 10);
        $html = $this->html($source);
        self::assertSame(BlockParser::MAX_DEPTH, substr_count($html, '<blockquote class="quote" dir="auto">'));
        $this->assertSafeHtml($html);
    }

    public function testSpoilers(): void
    {
        self::assertSame(
            '<details class="spoiler" dir="auto"><summary>Spoiler</summary><div class="spoiler__body"><p>secret</p></div></details>',
            $this->html("[spoiler]\nsecret\n[/spoiler]"),
        );
        self::assertStringContainsString('<summary>Act &quot;3&quot; &amp; more</summary>', $this->html("[spoiler=Act \"3\" & more]\nx\n[/spoiler]"));
        self::assertStringContainsString('<summary>The [end]</summary>', $this->html("[spoiler=\"The [end]\"]\nx\n[/spoiler]"));
    }

    public function testTabsInIndentation(): void
    {
        self::assertSame("<ul dir=\"auto\">\n<li>a\n<ul dir=\"auto\">\n<li>b</li>\n</ul></li>\n</ul>", $this->html("- a\n\t- b"));
    }

    public function testWindowsNewlinesAndControlCharacters(): void
    {
        self::assertSame("<p>a<br>b</p>\n<p>c</p>", $this->html("a\r\nb\r\n\r\nc"));
        self::assertSame('<p>ab</p>', $this->html("a\x00\x07b"));
    }
}
