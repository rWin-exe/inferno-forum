<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Formatter;

use Inferno\Formatter\FormatOptions;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/FormatterTestCase.php';

final class InlineSyntaxTest extends FormatterTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function inlineCases(): iterable
    {
        yield 'strong' => ['**bold**', '<p><strong>bold</strong></p>'];
        yield 'strong underscores' => ['__bold__', '<p><strong>bold</strong></p>'];
        yield 'emphasis' => ['*em* and _em_', '<p><em>em</em> and <em>em</em></p>'];
        yield 'strong + em' => ['***both***', '<p><em><strong>both</strong></em></p>'];
        yield 'nested' => ['**bold *and em* bold**', '<p><strong>bold <em>and em</em> bold</strong></p>'];
        yield 'strike' => ['~~gone~~', '<p><del>gone</del></p>'];
        yield 'single tilde is text' => ['~a~', '<p>~a~</p>'];
        yield 'triple tilde is text inline' => ['x ~~~a~~~', '<p>x ~~~a~~~</p>'];
        yield 'inline spoiler' => ['||secret||', '<p><span class="spoiler-inline" tabindex="0">secret</span></p>'];
        yield 'single pipe is text' => ['a | b', '<p>a | b</p>'];
        yield 'snake_case stays' => ['snake_case_word and __init__ call', '<p>snake_case_word and <strong>init</strong> call</p>'];
        yield 'intraword star emphasis' => ['un*frigging*believable', '<p>un<em>frigging</em>believable</p>'];
        yield 'unmatched star' => ['2 * 3 = 6', '<p>2 * 3 = 6</p>'];
        yield 'rule of three' => ['*foo**bar**baz*', '<p><em>foo<strong>bar</strong>baz</em></p>'];
        yield 'emphasis needs flanking' => ['a * b * c', '<p>a * b * c</p>'];
        yield 'code span' => ['use `<b>` tags', '<p>use <code>&lt;b&gt;</code> tags</p>'];
        yield 'code span double backticks' => ['``a ` b``', '<p><code>a ` b</code></p>'];
        yield 'code span strips one space' => ['` x `', '<p><code>x</code></p>'];
        yield 'unmatched backticks' => ['``a`', '<p>``a`</p>'];
        yield 'code is literal' => ['`**not** @bob :fire: https://x.y`', '<p><code>**not** @bob :fire: https://x.y</code></p>'];
        yield 'backslash escapes' => ['\\*not em\\* \\_ \\` \\\\', '<p>*not em* _ ` \\</p>'];
        yield 'backslash before letter stays' => ['C:\\path', '<p>C:\\path</p>'];
        yield 'emoji' => [':fire: :+1: :100:', '<p>🔥 👍 💯</p>'];
        yield 'maybe an emoji of the board' => ['Hi :fox:!', '<p>Hi <span data-emoji="fox">:fox:</span>!</p>'];
        yield 'emoji one after another' => [':fox::fire::fox_2:', '<p><span data-emoji="fox">:fox:</span>🔥<span data-emoji="fox_2">:fox_2:</span></p>'];
        yield 'emoji in emphasis' => ['**:fox:**', '<p><strong><span data-emoji="fox">:fox:</span></strong></p>'];
        yield 'no emoji in times, names and code' => ['10:30:45 std::string::size a:b:c `:fox:` :x', '<p>10:30:45 std::string::size a:b:c <code>:fox:</code> :x</p>'];
        yield 'no emoji without letters or in capitals' => [':12: :Fox: :f: :a b:', '<p>:12: :Fox: :f: :a b:</p>'];
        yield 'escaped emoji' => ['\\:fox:', '<p>:fox:</p>'];
        yield 'html is text' => ['<b>hi</b> & <i>', '<p>&lt;b&gt;hi&lt;/b&gt; &amp; &lt;i&gt;</p>'];
        yield 'quotes escaped' => ['"double" \'single\'', '<p>&quot;double&quot; &apos;single&apos;</p>'];
        yield 'hard break with backslash' => ["a\\\nb", '<p>a<br>b</p>'];
    }

    #[DataProvider('inlineCases')]
    public function testInlineSyntax(string $source, string $expected): void
    {
        $html = $this->html($source);
        self::assertSame($expected, $html);
        $this->assertSafeHtml($html, $source);
    }

    public function testLinks(): void
    {
        self::assertSame(
            '<p><a href="https://example.com/" rel="nofollow ugc noopener">site</a></p>',
            $this->html('[site](https://example.com)'),
        );
        self::assertSame(
            '<p><a href="https://example.com/a?b=c" rel="nofollow ugc noopener" title="The &quot;Title&quot;">x</a></p>',
            $this->html('[x](https://example.com/a?b=c "The \"Title\"")'),
        );
        self::assertSame('<p><a href="/threads/5">internal</a></p>', $this->html('[internal](/threads/5)'));
        self::assertSame('<p><a href="https://forum.example/x">same host</a></p>', $this->html('[same host](https://forum.example/x)'));
        self::assertSame('<p><a href="mailto:a@b.com" rel="nofollow ugc noopener">mail</a></p>', $this->html('[mail](mailto:a@b.com)'));
        self::assertSame(
            '<p><a href="https://en.wikipedia.org/wiki/PHP_(language)" rel="nofollow ugc noopener">w</a></p>',
            $this->html('[w](https://en.wikipedia.org/wiki/PHP_(language))'),
        );
        self::assertSame('<p><a href="https://a.example/b%20c" rel="nofollow ugc noopener">angle</a></p>', $this->html('[angle](<https://a.example/b c>)'));
    }

    public function testLinkTextFormattingAndNoNestedLinks(): void
    {
        self::assertSame(
            '<p><a href="https://a.example/" rel="nofollow ugc noopener">a <strong>bold</strong> link</a></p>',
            $this->html('[a **bold** link](https://a.example)'),
        );
        self::assertSame(
            '<p><a href="https://outer.example/" rel="nofollow ugc noopener">see https://inner.example</a></p>',
            $this->html('[see https://inner.example](https://outer.example)'),
        );
        self::assertSame(
            '<p>[outer <a href="https://inner.example/" rel="nofollow ugc noopener">inner</a>](<a href="https://outer.example/" rel="nofollow ugc noopener">https://outer.example</a>)</p>',
            $this->html('[outer [inner](https://inner.example)](https://outer.example)'),
        );
    }

    public function testNofollowCanBeDisabled(): void
    {
        self::assertSame(
            '<p><a href="https://a.example/" rel="noopener">x</a></p>',
            $this->html('[x](https://a.example)', self::options(nofollow: false)),
        );
    }

    public function testBareUrlInsideLinkTextDoesNotSwallowTheLink(): void
    {
        self::assertSame(
            '<p><a href="https://b.example/" rel="nofollow ugc noopener">docs at https://a.example/x</a></p>',
            $this->html('[docs at https://a.example/x](https://b.example)'),
        );
        self::assertSame(
            '<p>[<a href="https://a.example/x" rel="nofollow ugc noopener">https://a.example/x</a>]</p>',
            $this->html('[https://a.example/x]'),
        );
    }

    public function testInvalidLinkSyntaxStaysText(): void
    {
        self::assertSame(
            '<p>[not a link] (<a href="https://a.example/" rel="nofollow ugc noopener">https://a.example</a>)</p>',
            $this->html('[not a link] (https://a.example)'),
        );
        self::assertSame('<p>[ref][label]</p>', $this->html('[ref][label]'));
        self::assertSame(
            '<p>[unclosed](<a href="https://a.example/" rel="nofollow ugc noopener">https://a.example</a></p>',
            $this->html('[unclosed](https://a.example'),
        );
        self::assertSame('<p>[x](not a url)</p>', $this->html('[x](not a url)'));
    }

    public function testRejectedUrlsRenderLinkTextOnly(): void
    {
        self::assertSame('<p>click</p>', $this->html('[click](javascript:alert(1))'));
        self::assertSame('<p>proto</p>', $this->html('[proto](//evil.example)'));
        self::assertSame('<p>creds</p>', $this->html('[creds](https://user:pass@evil.example)'));
        self::assertSame('<p>rel</p>', $this->html('[rel](relative/path)'));
    }

    public function testAutolinks(): void
    {
        self::assertSame(
            '<p>Go to <a href="https://example.com/path?q=1" rel="nofollow ugc noopener">https://example.com/path?q=1</a>.</p>',
            $this->html('Go to https://example.com/path?q=1.'),
        );
        self::assertSame(
            '<p>(<a href="https://example.com/x" rel="nofollow ugc noopener">https://example.com/x</a>)</p>',
            $this->html('(https://example.com/x)'),
        );
        self::assertSame(
            '<p><a href="http://www.example.com/" rel="nofollow ugc noopener">www.example.com</a>!</p>',
            $this->html('www.example.com!'),
        );
        self::assertSame(
            '<p><a href="https://example.com/" rel="nofollow ugc noopener">https://example.com</a></p>',
            $this->html('<https://example.com>'),
        );
        self::assertSame('<p>xhttps://example.com and foo.www.bar</p>', $this->html('xhttps://example.com and foo.www.bar'));
        self::assertSame('<p>https:// alone</p>', $this->html('https:// alone'));
        self::assertSame(
            '<p data-link-card><a href="https://xn--e1afmkfd.xn--p1ai/" rel="nofollow ugc noopener">https://пример.рф</a></p>',
            $this->html('https://пример.рф'),
        );
    }

    public function testAutolinkTrailingParenthesisHandling(): void
    {
        self::assertSame(
            '<p data-link-card><a href="https://en.wikipedia.org/wiki/Foo_(bar)" rel="nofollow ugc noopener">https://en.wikipedia.org/wiki/Foo_(bar)</a></p>',
            $this->html('https://en.wikipedia.org/wiki/Foo_(bar)'),
        );
        self::assertSame(
            '<p>(see <a href="https://a.example/x" rel="nofollow ugc noopener">https://a.example/x</a>))</p>',
            $this->html('(see https://a.example/x))'),
        );
    }

    public function testImages(): void
    {
        self::assertSame(
            '<p><img src="https://img.example/cat.png" alt="A cat" loading="lazy" decoding="async" referrerpolicy="no-referrer"></p>',
            $this->html('![A cat](https://img.example/cat.png)'),
        );
        self::assertSame(
            '<p><img src="https://img.example/c.png" alt="t" title="Title" loading="lazy" decoding="async" referrerpolicy="no-referrer"></p>',
            $this->html('![t](https://img.example/c.png "Title")'),
        );
        self::assertSame('<p>alt only</p>', $this->html('![alt only](javascript:alert(1))'));
        self::assertSame('<p>local</p>', $this->html('![local](/images/x.png)'));
    }

    public function testImagesDisabledRenderAsLinks(): void
    {
        self::assertSame(
            '<p><a href="https://img.example/cat.png" rel="nofollow ugc noopener">A cat</a></p>',
            $this->html('![A cat](https://img.example/cat.png)', self::options(allowImages: false)),
        );
    }

    public function testLinkedImage(): void
    {
        $html = $this->html('[![badge](https://img.example/b.svg)](https://ci.example)');
        self::assertSame(
            '<p><a href="https://ci.example/" rel="nofollow ugc noopener"><img src="https://img.example/b.svg" alt="badge" loading="lazy" decoding="async" referrerpolicy="no-referrer"></a></p>',
            $html,
        );
        $this->assertSafeHtml($html);
    }

    public function testMentions(): void
    {
        self::assertSame(
            '<p>Hi <a class="mention" href="/members/7" data-user-id="7">@Bob</a>!</p>',
            $this->html('Hi @bob!'),
        );
        self::assertSame(
            '<p><a class="mention" href="/members/8" data-user-id="8">@Lisa Marie</a> and <a class="mention" href="/members/9" data-user-id="9">@Zoë</a>.</p>',
            $this->html('@"Lisa Marie" and @Zoë.'),
        );
        self::assertSame('<p><a class="mention" href="/members/10" data-user-id="10">@O.neil</a></p>', $this->html('@O.Neil'));
    }

    public function testUnresolvedMentionsAndEmailsStayText(): void
    {
        self::assertSame('<p>@nobody and me@bob.com and @ alone and @&quot;unclosed</p>', $this->html('@nobody and me@bob.com and @ alone and @"unclosed'));
        self::assertSame('<p>x@bob</p>', $this->html('x@bob'));
    }

    public function testMentionWithoutMemberUrlRendersSpan(): void
    {
        $html = $this->format('@bob', new FormatOptions())->html;
        self::assertSame('<p><span class="mention" data-user-id="7">@Bob</span></p>', $html);
    }

    public function testMentionsInsideLinksAreNotLinked(): void
    {
        self::assertSame(
            '<p><a href="https://a.example/" rel="nofollow ugc noopener">ask @bob</a></p>',
            $this->html('[ask @bob](https://a.example)'),
        );
    }

    public function testMentionResolverIsCalledOnceWithDistinctNames(): void
    {
        $resolver = self::resolver();
        $this->format("@bob @Bob @BOB @\"Lisa Marie\"\n\n> @zoë", resolver: $resolver);
        self::assertCount(1, $resolver->calls);
        self::assertSame(['bob', 'Lisa Marie', 'zoë'], $resolver->calls[0]);
    }

    public function testAttachments(): void
    {
        self::assertSame(
            '<p><a href="/attachments/5" class="attachment attachment--image"><img src="/attachments/5/thumb" alt="cat.png" loading="lazy" decoding="async" width="800" height="600"></a></p>',
            $this->html('[attach=5]'),
        );
        self::assertSame('<p>See <a href="/attachments/6" class="attachment attachment--file">report.pdf</a></p>', $this->html('See [attach=6]'));
        self::assertSame('<p>gone: </p>', $this->html('gone: [attach=99]'));
        self::assertSame('<p>evil.png</p>', $this->html('[attach=7]'));
    }

    public function testAttachmentImageInInlineModeIsLink(): void
    {
        self::assertSame(
            '<p><a href="/attachments/5" class="attachment attachment--file">cat.png</a></p>',
            $this->html('[attach=5]', self::options(inline: true)),
        );
    }

    public function testSpecialCharactersAtEdges(): void
    {
        foreach (['*', '**', '_', '`', '[', ']', '![', '!', '@', ':', '<', '\\', '||', '~~', '[attach=', 'http://', 'www.'] as $edge) {
            $html = $this->html($edge);
            $this->assertSafeHtml($html, $edge);
            self::assertNotSame('', $html, $edge);
        }
        // A lone "*" is an empty list item, exactly as in CommonMark.
        self::assertSame("<ul dir=\"auto\">\n<li></li>\n</ul>", $this->html('*'));
    }
}
