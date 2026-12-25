<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\Markup\CodesInHtml;
use Inferno\Import\WordPress\WordPressMarkup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WordPressMarkupTest extends TestCase
{
    /** Member "mira-b" (here "Mira B.") and post 12 (here 120, by Jonas) came over. */
    private static function markup(bool $codes = false, bool $smilies = true): WordPressMarkup
    {
        return new WordPressMarkup(
            static fn (string $name): ?string => $name === 'mira-b' ? 'Mira B.' : null,
            static fn (int $post): ?int => $post === 12 ? 120 : null,
            static fn (int $post): string => $post === 120 ? 'Jonas' : '',
            'wp-content/uploads',
            ['example.org'],
            $codes ? CodesInHtml::asHtml(...) : null,
            $smilies,
        );
    }

    /** @return iterable<string, array{0: string, 1: string, 2?: bool}> */
    public static function texts(): iterable
    {
        yield 'paragraphs and lines' => ["One\r\nline &amp; <strong>two</strong>.\r\n\r\nTwo &lt;b&gt;", "One\nline & **two**.\n\nTwo <b>"];
        yield 'what looks like Markdown is text' => ["# no *heading*\n1. no list", "\\# no \\*heading\\*\n1\\. no list"];
        yield 'code between backticks, as bbPress keeps it' => [
            "Try <code>\$a[&#039;b&#039;]</code>:\n<pre><code>if (\$a &lt; 1) {\n\n    echo &quot;[b]:)&quot;;\n}</code></pre>\nDone",
            "Try `\$a['b']`:\n\n```\nif (\$a < 1) {\n\n    echo \"[b]:)\";\n}\n```\n\nDone",
        ];
        yield 'lists' => ["<ul>\n\t<li>one</li>\n\t<li>two <em>and</em></li>\n</ul>\nafter", "- one\n- two *and*\n\nafter"];
        yield 'numbered lists, deleted and inserted' => ['<ol><li><del datetime="2023-01-01T00:00:00+00:00">old</del> <ins>new</ins></li></ol>', '1. ~~old~~ new'];
        yield 'links' => ['<a href="https://x.example/a(b)" rel="nofollow">here</a> https://y.example/ <a href="https://z.example/">https://z.example/</a>', '[here](https://x.example/a%28b%29) https://y.example/ https://z.example/'];
        yield 'a quote' => ["<blockquote>Hello\n\nyou</blockquote>\nYes", "[quote]\nHello\n\nyou\n[/quote]\n\nYes"];
        yield 'a quote that says whose it is' => [
            '<blockquote class="d4pbbc-quote"><div class="d4p-bbp-quote-title"><a href="https://example.org/forums/topic/x/page/2/#post-12">Jonas K. wrote:</a></div>Hello</blockquote>Yes',
            "[quote=\"Jonas K.\" post=120]\nHello\n[/quote]\n\nYes",
        ];
        yield 'the same where the line lost its element' => ['<blockquote><a href="https://example.org/forums/topic/x/#post-99">Jonas schrieb:</a>Hello</blockquote>', "[quote=\"Jonas\"]\nHello\n[/quote]"];
        yield 'a quote that begins with a link' => ['<blockquote><a href="https://x.example/">Look:</a> here</blockquote>', "[quote]\n[Look:](https://x.example/) here\n[/quote]"];
        yield 'smilies' => ['Fine :) (:D) http://x.example/:) :mrgreen: 10:P', 'Fine 🙂 (:D) http://x.example/:) 😁 10:P'];
        yield 'members' => ["@mira-b, @gone and mail@mira-b\n(@Mira-B) @mira-b-", "@\"Mira B.\", @gone and mail@mira-b\n(@\"Mira B.\") @\"Mira B.\"\\-"];
        yield 'a mention of BuddyPress' => ["<a class='bp-suggestions-mention' href='https://example.org/members/mira-b/' rel='nofollow'>@mira-b</a> hi, <a href='https://example.org/members/gone/'>@gone</a>", '@"Mira B." hi, [@gone](https://example.org/members/gone/)'];
        yield 'nobody is named in links and code' => ['<a href="https://x.example/">@mira-b</a>s <code>@mira-b</code>', '@"Mira B."s `@mira-b`'];
        yield 'codes are text without a plugin' => ['[b]no[/b] [quote]no[/quote]', '\[b\]no\[/b\] \[quote\]no\[/quote\]'];
        yield 'what the editor writes around images and addresses' => [
            '[caption id="attachment_5" width="300"]<img src="https://x.example/a.jpg" alt="A lake"> By the lake[/caption] [embed]https://www.youtube.com/watch?v=dQw4w9WgXcQ[/embed]',
            "![A lake](https://x.example/a.jpg) By the lake\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ",
        ];

        // GD bbPress Tools and bbPress2 BBCode
        yield 'looks' => ['[b]bold[/b] [i]it[/i] [u]under[/u] [size=20][color="red"]big[/color][/size] [s]gone[/s]', '**bold** *it* under big ~~gone~~', true];
        yield 'codes in code are text' => ['<code>[b]x[/b]</code> <pre><code>[i]</code></pre>', "`[b]x[/b]`\n\n```\n[i]\n```", true];
        yield 'a quote by its number' => ["[quote quote=12]Hello\n[b]you[/b][/quote]\nYes", "[quote=\"Jonas\" post=120]\nHello\n**you**\n[/quote]\n\nYes", true];
        yield 'a quote by its number that is gone' => ['[quote quote=99]Hello[/quote]', "[quote]\nHello\n[/quote]", true];
        yield 'a quote with a name' => ['[quote="Mira &amp; co"]Hello[/quote]', "[quote=\"Mira & co\"]\nHello\n[/quote]", true];
        yield 'addresses' => ['[url]https://x.example/a?b=1&amp;c=2[/url] [url="https://y.example/"]here[/url] [email]a@x.example[/email]', 'https://x.example/a?b=1&c=2 [here](https://y.example/) a@x.example', true];
        yield 'images and videos' => ["[img alt=\"A lake\"]https://x.example/a.png[/img]\n[youtube]dQw4w9WgXcQ[/youtube][vimeo]https://vimeo.com/76979871[/vimeo]", "![A lake](https://x.example/a.png)\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n\nhttps://vimeo.com/76979871", true];
        yield 'lists, a rule and a hidden text' => ["[list]\n[li]one[/li]\n[*]two\n[/list][hr][spoiler]end[/spoiler]", "- one\n- two\n\n---\n\n[spoiler]\nend\n[/spoiler]", true];
        yield 'notes are for whoever writes' => ['a[note]secret[/note]b [unknown]c[/unknown]', 'ab \[unknown\]c\[/unknown\]', true];
    }

    #[DataProvider('texts')]
    public function testSaysTheSameInMarkdown(string $html, string $markdown, bool $codes = false): void
    {
        self::assertSame($markdown, self::markup($codes)->markdown($html));
    }

    public function testFilesOfTheWebsiteAreNamedByTheirPath(): void
    {
        $markup = self::markup(true);
        $html = '<img src="https://www.example.org/wp-content/uploads/2023/01/a%20b-300x200.jpg" alt=""> <img src="http://other.example/wp-content/uploads/2023/01/c.jpg">'
            . '<a href="/wp-content/uploads/2023/01/d.png?x=1"><img class="x" src=\'/wp-content/uploads/2023/01/d-150x150.png\'></a> [img]https://example.org/blog/wp-content/uploads/e.gif[/img]';
        self::assertSame(['2023/01/a b-300x200.jpg', '2023/01/d-150x150.png', 'e.gif'], $markup->files($html));
        self::assertSame(
            '[attach=7] ![](http://other.example/wp-content/uploads/2023/01/c.jpg)[attach=8] ![](https://example.org/blog/wp-content/uploads/e.gif)',
            $markup->markdown($html, ['2023/01/a b-300x200.jpg' => 7, '2023/01/d-150x150.png' => 8]),
        );
        self::assertSame([], $markup->files('<img src="https://x.example/a.png"> wp-content/uploads/a.png'));
    }

    public function testSmiliesStayTextWhereNobodyWantedPictures(): void
    {
        self::assertSame('Fine :)', self::markup(smilies: false)->markdown('Fine :)'));
    }

    public function testPlainKeepsTheWords(): void
    {
        self::assertSame('Tents & more', self::markup()->plain("Tents &amp;\n <b>more</b>"));
        self::assertSame("Tents\n\nand more", self::markup()->plain("Tents\n\n\n<em>and</em>  more", lines: true));
        self::assertSame('', self::markup()->markdown(" \n"));
    }
}
