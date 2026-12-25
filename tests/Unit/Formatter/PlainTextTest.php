<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use Inferno\Formatter\PlainText;
use PHPUnit\Framework\Attributes\DataProvider;

final class PlainTextTest extends FormatterTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function messages(): iterable
    {
        yield 'paragraphs' => ["First paragraph\n\nSecond paragraph\nwith a break"];
        yield 'entities' => ["It's \"quoted\" & <escaped> — fine"];
        yield 'lists' => ["- apples\n- pears\n\n1. one\n2. two\n\n- [x] done\n- [ ] open"];
        yield 'headings and rules' => ["### Title\n\nBody text\n\n---\n\nAfter the rule"];
        yield 'code' => ["Use this:\n\n```php\n\$x = foo(\$y);\n```\n\nand `inline()` code"];
        yield 'markdown quotes' => ["> level one\n>> level two\n\nreply"];
        yield 'spoilers' => ["[spoiler=Ending]\nhidden words\n[/spoiler]\nand ||inline secret|| here"];
        yield 'table' => ["| Name | Value |\n|---|---|\n| alpha | beta |"];
        yield 'links, mentions, images' => ['See https://example.com/page and [docs](https://example.com/docs), @Bob ![A cat](https://img.example/cat.png)'];
    }

    /**
     * The index holds the words the message shows (quoted posts aside, see
     * below): nothing lost or added on the way from the stored HTML.
     */
    #[DataProvider('messages')]
    public function testSearchTextHasTheSameWordsAsAtPostingTime(string $source): void
    {
        $formatted = $this->format($source);
        // List markers ("1.", "- [x]") are layout in the posting-time text, not words.
        $atPostingTime = preg_replace('/^\s*(?:\d+\.|-) (?:\[[ x]\] )?/m', '', $formatted->text) ?? '';

        self::assertSame(self::words($atPostingTime), self::words(PlainText::forSearch($formatted->html)));
    }

    public function testSearchTextLeavesQuotedPostsOut(): void
    {
        $text = PlainText::forSearch($this->format("[quote=\"Alice Smith\" post=42]\nQuoted words\n[quote=B post=2]\ndeep inner\n[/quote]\n[/quote]\n> my own aside\n\nMy answer ||with a secret||")->html);

        // A quote would make every reply that repeats it a match; the member's own "> " lines and spoilers stay searchable.
        self::assertSame(['a', 'answer', 'aside', 'my', 'own', 'secret', 'with'], self::words($text));
    }

    public function testWordsNeverRunTogetherAcrossBlocks(): void
    {
        $text = PlainText::forSearch($this->format("First\n\nSecond\n\n- third\n- fourth\n\n| a | b |\n|---|---|\n| c | d |")->html);

        foreach (['First', 'Second', 'third', 'fourth', 'a', 'b', 'c', 'd'] as $word) {
            self::assertMatchesRegularExpression('/(^|\s)' . $word . '(\s|$)/', $text, $word);
        }
    }

    public function testExcerptsShowTheMessagesOwnWordsOnly(): void
    {
        $html = $this->format(
            "[quote=Ember post=3]\nSomeone else's words\n[/quote]\n> markdown quote\n\nI'd add one & more thing.\n\n"
            . "[spoiler=Ending]\nThe butler did it\n[/spoiler]\nWatch out: ||he dies||!",
        )->html;

        self::assertSame("I'd add one & more thing.\n\nWatch out: …!", PlainText::forExcerpt($html));
        self::assertSame("I'd add one & more thing. Watch out: …!", \Inferno\View\message_excerpt($html));
    }

    public function testDecodedTextIsEscapedAgainInExcerpts(): void
    {
        $html = $this->format('Try <script>alert(1)</script> &amp; see')->html;

        self::assertSame('Try <script>alert(1)</script> &amp; see', PlainText::forExcerpt($html));
        self::assertSame('Try &lt;script&gt;alert(1)&lt;/script&gt; &amp;amp; see', \Inferno\View\e(\Inferno\View\message_excerpt($html)));
    }

    public function testEmptyAndBrokenHtml(): void
    {
        self::assertSame('', PlainText::forSearch(''));
        self::assertSame('', PlainText::forExcerpt("  \n "));
        self::assertSame('unclosed bold', PlainText::forSearch('<p>unclosed <strong>bold'));
    }

    /**
     * @return list<string> distinct lower-case words
     */
    private static function words(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_unique($words));
        sort($words);
        return $words;
    }
}
