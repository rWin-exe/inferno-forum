<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\Vanilla\VanillaMarkup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VanillaMarkupTest extends TestCase
{
    /** Members 2 ("jane", here "jane 2") and 3 ("Max Mustermann") came over; so did comment 12 (here 120) and discussion 3 (here 30). */
    private static function markup(): VanillaMarkup
    {
        return new VanillaMarkup(
            static fn (string $name): ?string => ['jane' => 'jane 2', 'max mustermann' => 'Max Mustermann'][$name] ?? null,
            static fn (int $id): ?string => [2 => 'jane 2', 3 => 'Max Mustermann'][$id] ?? null,
            static fn (string $kind, int $id): ?int => ['comment:12' => 120, 'discussion:3' => 30]["{$kind}:{$id}"] ?? null,
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function html(): iterable
    {
        yield 'looks' => ['<b>bold</b> and <em>it</em>, <strike>gone</strike>, <code>a*b</code> <u>under</u>', '**bold** and *it*, ~~gone~~, `a*b` under'];
        yield 'words that look like Markdown stay words' => ['2 * 3 * 4 &lt;b&gt; [x]', '2 \* 3 \* 4 <b> \[x\]'];
        yield 'a line break shows as one, also after <br>' => ["one\ntwo<br />\nthree<br>four", "one\ntwo\nthree\nfour"];
        yield 'a blank line stays one' => ["one\n\ntwo", "one\n\ntwo"];
        yield 'line breaks around paragraphs show nothing' => ["<p>\n one </p>\n<p>two</p>\n", "one\n\ntwo"];
        yield 'lines side by side' => ['<div>one</div><div>two <span style="color:red">red</span></div>three', "one\ntwo red\nthree"];
        yield 'headings and a rule' => ['<h1>Title</h1>text<hr><h4>Small</h4>', "## Title\n\ntext\n\n---\n\n### Small"];
        yield 'links' => [
            '<a href="https://x.example/a?b=1&amp;c=2">link</a> <a href="https://y.example">https://y.example</a> <a href="javascript:alert(1)">bad</a> <a name="top">here</a>',
            '[link](https://x.example/a?b=1&c=2) https://y.example bad here',
        ];
        yield 'images' => ['<img src="https://x.example/a b.png" alt="A *tent*"> <img src="https://x.example/c.png" alt="IMG_12.png"> <img src="data:image/png;base64,AAAA"><img class="emoji" src="/e.png" alt=":smile:">', '![A \*tent\*](https://x.example/a%20b.png) ![](https://x.example/c.png) 🙂'];
        yield 'code keeps its lines, and says what it is' => ["Run:\n<pre><code class=\"lang-php\">if (\$a &lt; 1) {\n    b();\n}</code></pre>\ndone", "Run:\n\n```php\nif (\$a < 1) {\n    b();\n}\n```\n\ndone"];
        yield 'code of several lines without <pre>' => ["<code>one\ntwo</code>", "```\none\ntwo\n```"];
        yield 'lists' => ["<ul>\n<li>one</li>\n<li>two\n<ol><li>deep</li></ol></li>\n<ul><li>lost</li></ul>\n</ul>", "- one\n- two\n  1. deep\n  - lost"];
        yield 'a table' => ['<table><thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td><p>1</p></td><td>2</td></tr></tbody></table>', "| A | B |\n| --- | --- |\n| 1 | 2 |"];
        yield 'what is left out' => ['a<script>alert(1)</script><style>b{}</style><!-- c --><form><input value="x"><button>Go</button></form>d', 'ad'];
        yield 'a quote that names its author' => ['<blockquote class="Quote" rel="jane">Hello</blockquote>Yes', "[quote=\"jane 2\"]\nHello\n[/quote]\n\nYes"];
        yield 'a quote with a line for its author' => [
            '<blockquote class="UserQuote"><div class="QuoteAuthor"><a href="/profile/Max Mustermann">Max Mustermann</a> said: <a href="/discussion/comment/12#Comment_12" class="QuoteLink">»</a></div><div class="QuoteText"><p>Hello</p></div></blockquote>',
            "[quote=\"Max Mustermann\" post=120]\nHello\n[/quote]",
        ];
        yield 'a quote of nobody known' => ['<blockquote><div class="QuoteAuthor">Old Name schrieb:</div>Hi</blockquote>', "[quote=\"Old Name\"]\nHi\n[/quote]"];
        yield 'quotes and spoilers in BBCode' => ["[quote=\"jane;d-3\"]Hi[/quote]\n[spoiler]him[/spoiler]", "[quote=\"jane 2\" post=30]\nHi\n[/quote]\n\n[spoiler]\nhim\n[/spoiler]"];
        yield 'spoilers' => [
            '<div class="UserSpoiler"><div class="SpoilerTitle">The end: </div><div class="SpoilerReveal">show</div><div class="SpoilerText">him</div></div><details><summary>Spoiler</summary>her</details>',
            "[spoiler=\"The end\"]\nhim\n[/spoiler]\n\n[spoiler]\nher\n[/spoiler]",
        ];
        yield 'players' => [
            '<iframe width="1" src="//www.youtube.com/embed/dQw4w9WgXcQ?rel=0"></iframe><object><param name="movie" value="x"><embed src="http://www.youtube.com/v/dQw4w9WgXcQ&hl=de"></object><iframe src="https://player.vimeo.com/video/1234"></iframe>',
            "https://www.youtube.com/watch?v=dQw4w9WgXcQ\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n\nhttps://vimeo.com/1234",
        ];
        yield 'mentions by their names here' => ['Hi @jane, @"Max Mustermann" and @nobody! me@jane.example <code>@jane</code>', 'Hi @"jane 2", @"Max Mustermann" and @nobody! me@jane.example `@jane`'];
        yield 'smilies' => ['Yes :) :P and :lol:', 'Yes 🙂 😛 and 😂'];
        yield 'elements that never end' => ['<b>bold <i>both', '**bold *both***'];
    }

    #[DataProvider('html')]
    public function testHtmlBecomesMarkdown(string $html, string $markdown): void
    {
        self::assertSame($markdown, self::markup()->markdown($html, 'Html'));
    }

    public function testTheEditorsHtmlHasNoLineBreaksInItsText(): void
    {
        self::assertSame("one two\n\nthree", self::markup()->markdown("<p>one\ntwo&nbsp;</p>\n<p>&nbsp;</p><p>three\u{200B}</p>", 'Wysiwyg'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function rich(): iterable
    {
        yield 'lines' => ['[{"insert":"one\ntwo\n\nthree\n"}]', "one\ntwo\n\nthree"];
        yield 'looks that overlap' => [
            '[{"attributes":{"bold":true},"insert":"un"},{"attributes":{"bold":true,"italic":true},"insert":"believ"},{"attributes":{"bold":true},"insert":"able"},{"insert":" "},{"attributes":{"strike":true},"insert":"no"},{"attributes":{"code-inline":true},"insert":"x*y"},{"insert":"\n"}]',
            '**un*believ*able** ~~no~~`x*y`',
        ];
        yield 'a link' => ['[{"insert":"See "},{"attributes":{"link":"https://x.example"},"insert":"this "},{"attributes":{"link":"https://x.example","bold":true},"insert":"page"},{"insert":"\n"}]', 'See [this **page**](https://x.example)'];
        yield 'headings' => ['[{"insert":"Title"},{"attributes":{"header":{"level":2,"ref":""}},"insert":"\n"},{"insert":"Sub"},{"attributes":{"header":4},"insert":"\n"},{"insert":"text\n"}]', "## Title\n\n### Sub\n\ntext"];
        yield 'quoted, hidden and code lines belong together' => [
            '[{"insert":"a"},{"attributes":{"blockquote-line":true},"insert":"\n"},{"insert":"b"},{"attributes":{"blockquote-line":true},"insert":"\n"},{"insert":"c"},{"attributes":{"spoiler-line":true},"insert":"\n"},{"insert":"if (*)"},{"attributes":{"codeBlock":true},"insert":"\n"},{"insert":"  end"},{"attributes":{"codeBlock":true},"insert":"\n"}]',
            "[quote]\na\nb\n[/quote]\n\n[spoiler]\nc\n[/spoiler]\n\n```\nif (*)\n  end\n```",
        ];
        yield 'lists, in both ways they were stored' => [
            '[{"insert":"one"},{"attributes":{"list":{"depth":0,"type":"bullet"}},"insert":"\n"},{"insert":"deep"},{"attributes":{"list":{"depth":1,"type":"ordered"}},"insert":"\n"},{"insert":"two"},{"attributes":{"list":{"depth":0,"type":"bullet"}},"insert":"\n"},{"insert":"first"},{"attributes":{"list":"ordered"},"insert":"\n"}]',
            "- one\n  1. deep\n- two\n\n1. first",
        ];
        yield 'mentions and emoji' => [
            '[{"insert":"Hi "},{"insert":{"mention":{"name":"jane","userID":2}}},{"insert":" and "},{"insert":{"mention":{"name":"Gone","userID":99}}},{"insert":" "},{"insert":{"emoji":{"emojiChar":"🎉"}}},{"insert":" :)\n"}]',
            'Hi @"jane 2" and \@Gone 🎉 :)',
        ];
        yield 'a quoted comment' => [
            '[{"insert":{"embed-external":{"data":{"embedType":"quote","recordType":"comment","recordID":12,"insertUser":{"userID":3,"name":"Max Mustermann"},"format":"Rich","bodyRaw":[{"attributes":{"bold":true},"insert":"Hello"},{"insert":"\n"}]}}}},{"insert":"Yes\n"}]',
            "[quote=\"Max Mustermann\" post=120]\n**Hello**\n[/quote]\n\nYes",
        ];
        yield 'a quoted discussion, as it was stored at first' => [
            '[{"insert":{"embed-external":{"data":{"type":"quote","attributes":{"discussionID":3,"insertUser":{"name":"jane"},"format":"Markdown","bodyRaw":"*Hello*","body":"<p><em>Hello</em></p>"}}}}}]',
            "[quote=\"jane 2\" post=30]\n*Hello*\n[/quote]",
        ];
        yield 'what comes from elsewhere' => [
            '[{"insert":"Look:"},{"insert":{"embed-external":{"data":{"type":"image","url":"https://x.example/a.png","attributes":{}}}}},{"insert":{"embed-external":{"data":{"embedType":"youtube","url":"https://www.youtube.com/watch?v=dQw4w9WgXcQ"}}}},{"insert":{"embed-external":{"loaderData":{"type":"link","link":"https://y.example/page"}}}},{"insert":"\n"}]',
            "Look:\n![](https://x.example/a.png)\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n\nhttps://y.example/page",
        ];
        yield 'a file that did not come over' => ['[{"insert":{"embed-external":{"data":{"embedType":"file","url":"https://f.example/uploads/9/a.zip","name":"a.zip","attributes":{"mediaID":9}}}}}]', '[a.zip](https://f.example/uploads/9/a.zip)'];
        yield 'the later format' => [
            '[{"type":"h2","children":[{"text":"Title"}]},{"type":"p","children":[{"text":"Hi "},{"type":"@","children":[{"text":""}],"name":"jane","userID":2},{"text":", "},{"text":"bold","bold":true},{"text":" "},{"type":"a","url":"https://x.example","children":[{"text":"link"}]}]},'
            . '{"type":"ul","children":[{"type":"li","children":[{"type":"lic","children":[{"text":"one"}]},{"type":"ol","children":[{"type":"li","children":[{"type":"lic","children":[{"text":"deep"}]}]}]}]}]},'
            . '{"type":"blockquote","children":[{"type":"blockquote-line","children":[{"text":"said"}]}]},{"type":"code_block","lang":"php","children":[{"type":"code_line","children":[{"text":"a();"}]},{"type":"code_line","children":[{"text":"b();"}]}]},'
            . '{"type":"table","children":[{"type":"thead","children":[{"type":"tr","children":[{"type":"th","children":[{"type":"p","children":[{"text":"A"}]}]},{"type":"th","children":[{"type":"p","children":[{"text":"B"}]}]}]}]},{"type":"tbody","children":[{"type":"tr","children":[{"type":"td","children":[{"type":"p","children":[{"text":"1"}]}]},{"type":"td","children":[{"type":"p","children":[{"text":"2"}]}]}]}]}]},'
            . '{"type":"rich_embed_card","dataSourceType":"url","url":"https://y.example/page","embedData":{"embedType":"link","url":"https://y.example/page"},"children":[{"text":""}]}]',
            "## Title\n\nHi @\"jane 2\", **bold** [link](https://x.example)\n\n- one\n  1. deep\n\n[quote]\nsaid\n[/quote]\n\n```php\na();\nb();\n```\n\n| A | B |\n| --- | --- |\n| 1 | 2 |\n\nhttps://y.example/page",
        ];
        yield 'nothing' => ['[]', ''];
        yield 'text that is no JSON' => ['Just *text*', 'Just \*text\*'];
    }

    #[DataProvider('rich')]
    public function testTheEditorsFormatsBecomeMarkdown(string $stored, string $markdown): void
    {
        self::assertSame($markdown, self::markup()->markdown(str_replace("\n", '\n', $stored), 'Rich'));
    }

    public function testQuotesWithinQuotesEndSomewhere(): void
    {
        $stored = [['insert' => "end\n"]];
        for ($i = 0; $i < 30; $i++) {
            $stored = [['insert' => ['embed-external' => ['data' => ['embedType' => 'quote', 'format' => 'Rich', 'bodyRaw' => $stored, 'insertUser' => ['name' => 'jane']]]]], ['insert' => "level {$i}\n"]];
        }
        $markdown = self::markup()->markdown((string) json_encode($stored), 'rich');
        self::assertSame(4, substr_count($markdown, '[quote='));
        self::assertStringContainsString('level 29', $markdown);
    }

    /** @return iterable<string, array{string, string}> */
    public static function markdown(): iterable
    {
        yield 'Markdown stays as it is' => ["# Title\n\n**bold** and [link](https://x.example)\n\n- one\n- two", "# Title\n\n**bold** and [link](https://x.example)\n\n- one\n- two"];
        yield 'a quote that names its author' => ["> @jane said:\n> Hello\n> there\n\nYes", "[quote=\"jane 2\"]\nHello\nthere\n[/quote]\n\nYes"];
        yield 'a name with a space, in another language, with a link' => ["> @Max Mustermann hat geschrieben: [»](/discussion/comment/12#Comment_12)\n> Hallo", "[quote=\"Max Mustermann\" post=120]\nHallo\n[/quote]"];
        yield 'an author nobody knows' => ["> @\"Old Name\" said:\n> Hi", "[quote=\"Old Name\"]\nHi\n[/quote]"];
        yield 'a quote that names nobody' => ["> Remember:\n> one", "> Remember:\n> one"];
        yield 'quotes in quotes' => ["> @jane said:\n> > @Max Mustermann said:\n> > deep\n>\n> Yes", "[quote=\"jane 2\"]\n[quote=\"Max Mustermann\"]\ndeep\n[/quote]\n\nYes\n[/quote]"];
        yield 'a spoiler' => ["Who?\n>! him\n>! her", "Who?\n\n[spoiler]\nhim\nher\n[/spoiler]"];
        yield 'quotes and spoilers in BBCode' => [
            "[quote=\"jane;c-12\"]Hello[/quote]Yes [spoiler]him[/spoiler] or [spoiler]her[/spoiler]\n[spoiler]them[/spoiler]\n```\n[quote]a[/quote]\n```",
            "[quote=\"jane 2\" post=120]\nHello\n[/quote]\nYes ||him|| or ||her||\n[spoiler]\nthem\n[/spoiler]\n```\n[quote]a[/quote]\n```",
        ];
        yield 'HTML in a line, and characters written as HTML does' => ['a <b>bold</b> &amp; <u>under</u> &lt;b&gt;<br>next', "a **bold** & under <b>\nnext"];
        yield 'HTML as a block' => ["Look:\n<blockquote class=\"Quote\" rel=\"jane\">\nHello *you*\n</blockquote>\n*Yes*", "Look:\n\n[quote=\"jane 2\"]\nHello \\*you\\*\n[/quote]\n\n*Yes*"];
        yield 'code is left alone' => ["`<b>` @jane\n\n```html\n<b>@jane</b> &amp;\n```\n\n    > @jane said:\n", "`<b>` @\"jane 2\"\n\n```html\n<b>@jane</b> &amp;\n```\n\n    > @jane said:"];
    }

    #[DataProvider('markdown')]
    public function testMarkdownIsMostlyTheSame(string $stored, string $markdown): void
    {
        self::assertSame($markdown, self::markup()->markdown($stored, 'Markdown'));
    }

    public function testBbCodeAndPlainText(): void
    {
        self::assertSame("[quote=\"jane 2\" post=120]\nHello\n[/quote]\n\n**Yes** 🙂", self::markup()->markdown('[quote="jane;c-12"]Hello[/quote][b]Yes[/b] :)', 'BBCode'));
        self::assertSame("[quote=\"Max Mustermann\" post=120]\nHello\n[/quote]", self::markup()->markdown('[quote="Max Mustermann;12"]Hello[/quote]', 'BBCode'));
        self::assertSame("\\*no\\* <b> & @\"jane 2\"\nhttps://x.example", self::markup()->markdown("*no* <b> &amp; @jane\nhttps://x.example", 'Text'));
        self::assertSame('no format: *HTML*', self::markup()->markdown('no format: <i>HTML</i>', ''));
        self::assertSame('Bold text', self::markup()->plain("<b>Bold</b>\n text", 'Html'));
    }

    public function testFilesOfTheForumBecomeAttachments(): void
    {
        $markup = self::markup();
        $files = ['path:editor/ab/a b.png' => 7, 'media:9' => 8, 'path:12/x.png' => 9];
        $html = '<a href="https://f.example/uploads/editor/ab/a%20b.png"><img src="/uploads/editor/ab/a%20b.png"></a> <a href="/discussion/download/9/a.zip">a.zip</a> <img src="https://other.example/uploads/no.png">';
        self::assertSame(['path:editor/ab/a b.png', 'media:9', 'path:no.png'], $markup->files($html, 'Html'));
        self::assertSame('[attach=7] [attach=8] ![](https://other.example/uploads/no.png)', $markup->markdown($html, 'Html', $files));

        $rich = '[{"insert":{"embed-external":{"data":{"embedType":"image","url":"https:\/\/f.example\/uploads\/12\/x.png","name":"x.png","attributes":{"mediaID":12}}}}},{"insert":{"embed-external":{"data":{"embedType":"file","url":"https:\/\/f.example\/uploads\/9\/a.zip","attributes":{"mediaID":9,"name":"a.zip"}}}}},{"insert":"\n"}]';
        self::assertSame(['media:12', 'path:12/x.png', 'media:9', 'path:9/a.zip'], $markup->files($rich, 'Rich'));
        self::assertSame("[attach=9]\n[attach=8]", $markup->markdown($rich, 'Rich', $files));

        $markdown = "![shot](/uploads/12/x.png) `![no](/uploads/12/y.png)`\n<p><img src=\"/uploads/editor/ab/a%20b.png\"></p>";
        self::assertSame(['path:12/x.png', 'path:editor/ab/a b.png'], $markup->files($markdown, 'Markdown'));
        self::assertSame("[attach=9] `![no](/uploads/12/y.png)`\n\n[attach=7]", $markup->markdown($markdown, 'Markdown', $files));
        self::assertSame([], $markup->files('no files', 'Html'));
    }

    public function testDeepHtmlDoesNotEndTheImport(): void
    {
        self::assertSame('deep', self::markup()->markdown(str_repeat('<div>', 5000) . 'deep', 'Html'));
    }
}
