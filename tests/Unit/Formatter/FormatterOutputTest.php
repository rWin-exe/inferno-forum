<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use Inferno\Formatter\FormatOptions;
use Inferno\Formatter\Formatter;
use Inferno\Formatter\Internal\Sanitizer;

require_once __DIR__ . '/FormatterTestCase.php';

final class FormatterOutputTest extends FormatterTestCase
{
    public function testMentionedUserIdsExcludeQuotesAndUnresolved(): void
    {
        $result = $this->format("@bob hi @nobody @\"Lisa Marie\" @bob\n\n[quote=X post=3]\n@zoë in a quote\n[/quote]");
        self::assertSame([7, 8], $result->mentionedUserIds);
    }

    public function testQuotedPostIdsOnlyDirectQuotes(): void
    {
        $result = $this->format("[quote=A post=10]\n[quote=B post=11]\nx\n[/quote]\n[/quote]\n\n- item\n\n  [quote=C post=12]\n  y\n  [/quote]\n\n[quote=D post=10]\nagain\n[/quote]");
        self::assertSame([10, 12], $result->quotedPostIds);
    }

    public function testAttachmentIdsOnlyResolved(): void
    {
        $result = $this->format('[attach=5] [attach=99] [attach=6] [attach=5]');
        self::assertSame([5, 6], $result->attachmentIds);
    }

    public function testLinkCountCountsExternalLinksAndImages(): void
    {
        $result = $this->format('[a](https://a.example) [b](/internal) https://c.example ![i](https://img.example/i.png) [same](https://forum.example/x) [bad](javascript:x) @bob [attach=5]');
        self::assertSame(3, $result->linkCount);
    }

    public function testPlainTextOutput(): void
    {
        $source = "# Title\n\nSome **bold** text with [a link](https://a.example) and ![alt text](https://i.example/x.png).\n\n"
            . "- one\n- two\n\n> quoted line\n\n```\ncode()\n```\n\n| h1 | h2 |\n|----|----|\n| c1 | c2 |\n\n"
            . "[quote=Alice post=1]\nShe said\n[quote=Bob post=2]\nnested is dropped\n[/quote]\n[/quote]\n\n[spoiler=Twist]\nhidden text\n[/spoiler]\n\n@bob :fire:";
        $text = $this->format($source)->text;

        self::assertSame(
            "Title\n\nSome bold text with a link and alt text.\n\n- one\n- two\n\n> quoted line\n\ncode()\n\nh1 | h2\nc1 | c2\n\n"
            . "Alice:\n> She said\n\nTwist\nhidden text\n\n@Bob 🔥",
            $text,
        );
        self::assertStringNotContainsString('nested is dropped', $text);
        self::assertStringNotContainsString('<', strip_tags($text) === $text ? '' : '<');
    }

    public function testPlainTextKeepsUnsafeCharactersUnescaped(): void
    {
        self::assertSame('a < b && "c"', $this->format('a < b && "c"')->text);
    }

    public function testInlineModeForSignatures(): void
    {
        $options = self::options(inline: true);
        $html = $this->html("# not a heading\n- not a list\n> not a quote\n**bold** [link](https://a.example) ![img](https://i.example/x.png)\n\nsecond paragraph", $options);
        self::assertSame(
            '<p># not a heading<br>- not a list<br>&gt; not a quote<br><strong>bold</strong> '
            . '<a href="https://a.example/" rel="nofollow ugc noopener">link</a> '
            . '<a href="https://i.example/x.png" rel="nofollow ugc noopener">img</a></p>' . "\n<p>second paragraph</p>",
            $html,
        );
        $this->assertSafeHtml($html);

        // Fences are not blocks here; the backtick runs form an inline code span instead.
        self::assertSame('<p><code>code</code></p>', $this->html("```\ncode\n```", $options));
        self::assertSame('<p>[quote]<br>x<br>[/quote]</p>', $this->html("[quote]\nx\n[/quote]", $options));
    }

    public function testDefaultOptionsAndNoResolver(): void
    {
        $formatter = new Formatter();
        $result = $formatter->format('**hi** @bob [attach=5] [q](https://a.example)');
        self::assertSame('<p><strong>hi</strong> @bob  <a href="https://a.example/" rel="nofollow ugc noopener">q</a></p>', $result->html);
        self::assertSame([], $result->mentionedUserIds);
        self::assertSame([], $result->attachmentIds);
        self::assertInstanceOf(FormatOptions::class, new FormatOptions());
    }

    public function testDeterministicOutput(): void
    {
        $source = "Hello @bob\n\n- [x] a\n- b\n\n| a |\n|---|\n| 1 |\n\n[quote=A post=1]\nq\n[/quote]\n\nhttps://example.com/x_(y) ||s|| ~~d~~ `c`";
        $first = $this->format($source);
        for ($i = 0; $i < 5; $i++) {
            self::assertEquals($first, $this->format($source));
        }
    }

    public function testInputIsCappedAndScrubbed(): void
    {
        $big = str_repeat('a', Sanitizer::MAX_BYTES + 1000);
        $html = $this->html($big);
        self::assertSame(Sanitizer::MAX_BYTES + 7, strlen($html)); // <p> + </p>

        self::assertSame('<p>a?b</p>', $this->html("a\xFFb"));
        self::assertSame('<p>ab</p>', $this->html("a\u{202E}b\u{2066}\u{FEFF}"));
        self::assertSame("<p>\u{200D}👩\u{200D}👩\u{200D}👧</p>", $this->html("\u{200D}👩\u{200D}👩\u{200D}👧"));
    }

    public function testQuoteForEditor(): void
    {
        self::assertSame("[quote=\"Bob\" post=9]\nHello **world**\n[/quote]\n", Formatter::quote('Hello **world**', 'Bob', 9));
    }

    public function testQuoteStripsNestedQuotes(): void
    {
        $quoted = Formatter::quote("Reply text\n\n[quote=\"Old\" post=1]\nold text\n[quote]\ndeeper\n[/quote]\n[/quote]\n\nMore", 'Ann', 5);
        self::assertSame("[quote=\"Ann\" post=5]\nReply text\n\nMore\n[/quote]\n", $quoted);
    }

    public function testQuoteTruncatesAndRepairs(): void
    {
        $source = "[spoiler=S]\n" . str_repeat('word ', 100) . "\n[/spoiler]";
        $quoted = Formatter::quote($source, 'Ann', 5, 50);
        self::assertStringStartsWith("[quote=\"Ann\" post=5]\n[spoiler=S]\nword word", $quoted);
        self::assertStringEndsWith("…\n[/spoiler]\n[/quote]\n", $quoted);

        $html = $this->html($quoted);
        self::assertSame(1, substr_count($html, '<blockquote class="quote" dir="auto"'));
        self::assertSame(1, substr_count($html, '<details class="spoiler" dir="auto">'));
        $this->assertSafeHtml($html);

        $fenced = Formatter::quote("```\n" . str_repeat("line\n", 50), 'Ann', 5, 30);
        $html = $this->html($fenced);
        self::assertStringContainsString('<pre tabindex="0" dir="ltr"><code>', $html);
        self::assertSame(1, substr_count($html, '<blockquote class="quote" dir="auto"'));
    }

    public function testQuoteNeutralisesStrayTags(): void
    {
        $quoted = Formatter::quote("[/quote]\nstill inside\n[quote]\nunclosed", 'Ann', 5);
        $html = $this->html($quoted);
        self::assertSame(1, substr_count($html, '<blockquote class="quote" dir="auto"'));
        self::assertStringContainsString('still inside', $html);
        self::assertStringContainsString('unclosed', $html);
        $this->assertSafeHtml($html);
    }

    public function testQuoteSanitisesUsername(): void
    {
        $quoted = Formatter::quote('x', "Evil\"] [/quote", 3);
        self::assertStringStartsWith("[quote=\"Evil /quote\" post=3]\n", $quoted);
        self::assertSame(1, substr_count($this->html($quoted), '<blockquote class="quote" dir="auto"'));
    }

    public function testQuoteIsGraphemeSafe(): void
    {
        $quoted = Formatter::quote(str_repeat('👩‍👩‍👧', 10), 'A', 1, 3);
        self::assertStringContainsString('👩‍👩‍👧👩‍👩‍👧👩‍👩‍👧 …', $quoted);
        self::assertTrue(mb_check_encoding($quoted, 'UTF-8'));
    }

    public function testMentionResolutionIsCapped(): void
    {
        $resolver = self::resolver();
        $source = implode(' ', array_map(static fn (int $i): string => '@user' . $i, range(1, Formatter::MAX_MENTIONS + 20))) . ' @bob';
        $this->format($source, resolver: $resolver);
        self::assertCount(1, $resolver->calls);
        self::assertCount(Formatter::MAX_MENTIONS, $resolver->calls[0]);
    }

    public function testQuoteWithoutUsername(): void
    {
        $quoted = Formatter::quote('text', '', 4);
        self::assertSame("[quote post=4]\ntext\n[/quote]\n", $quoted);
        self::assertStringContainsString('data-post-id="4"', $this->html($quoted));
    }

    public function testVersionConstant(): void
    {
        self::assertGreaterThanOrEqual(1, Formatter::VERSION);
    }
}
