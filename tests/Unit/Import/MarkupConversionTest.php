<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\Markup\BbCodeParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\S9eXmlParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MarkupConversionTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function bbcode(): iterable
    {
        yield 'emphasis, any case' => ['[B]Bold[/B], [i]italic[/i] and [s]gone[/s]', '**Bold**, *italic* and ~~gone~~'];
        yield 'link with query' => ['[URL=https://x.example/a?b=1&c=2]link[/URL]', '[link](https://x.example/a?b=1&c=2)'];
        yield 'bare link stays for autolinking' => ['[url]https://x.example/path[/url]', 'https://x.example/path'];
        yield 'unsafe link keeps only its text' => ['[url=javascript:alert(1)]click[/url]', 'click'];
        yield 'image' => ['[img]https://x.example/p.png[/img]', '![](https://x.example/p.png)'];
        yield 'unsafe image is text' => ['[img]javascript:x[/img]', 'javascript:x'];
        yield 'e-mail' => ['[email]a@b.example[/email] [email=c@d.example]mail me[/email]', 'a@b.example [mail me](mailto:c@d.example)'];
        yield 'nested quotes' => ['[quote="Anna"]outer [quote=Ben]inner[/quote][/quote]', "[quote=\"Anna\"]\nouter\n\n[quote=\"Ben\"]\ninner\n[/quote]\n[/quote]"];
        yield 'code keeps what looks like tags' => ["[code]if (a [b]) {\n  [i]x[/i]\n}[/code]", "```\nif (a [b]) {\n  [i]x[/i]\n}\n```"];
        yield 'nested lists' => ["[list=1][*]one[*]two\n[list][*]nested[/list][/list]", "1. one\n2. two\n   - nested"];
        yield 'spoiler with title' => ['[spoiler=Ending]He dies[/spoiler]', "[spoiler=\"Ending\"]\nHe dies\n[/spoiler]"];
        yield 'table' => ['[table][tr][td]a[/td][td]b[/td][/tr][tr][td]c[/td][td]d[/td][/tr][/table]', "| a | b |\n| --- | --- |\n| c | d |"];
        yield 'youtube' => ['[youtube]dQw4w9WgXcQ[/youtube]', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'];
        yield 'looks Markdown has no words for' => ['[color=red]red[/color] [size=20]big[/size] [u]under[/u]', 'red big under'];
        yield 'rule and alignment' => ["[center]Centered[/center]\n[hr]\nend", "Centered\n\n---\n\nend"];
        yield 'unclosed tag is text' => ['[b]bold never closed', '\[b\]bold never closed'];
        yield 'stray closing tag is dropped' => ['text [/i]more', 'text more'];
        yield 'what looks like Markdown stays text' => ['# no, *x* _y_ `z` ~~w~~ ||v|| \\ [x]', '\# no, \*x\* \_y\_ \`z\` \~\~w\~\~ \|\|v\|\| \\\\ \[x\]'];
        yield 'list markers at line starts stay text' => ["1. not a list\n- nor this\n> nor a quote", "1\\. not a list\n\\- nor this\n\\> nor a quote"];
        yield 'MyBB quote with single quotes' => ["[quote='Mira Doe' pid='12' dateline='1699995000']Hi[/quote]", "[quote=\"Mira Doe\"]\nHi\n[/quote]"];
        yield 'MyBB video and sized image' => ["[video=youtube]https://www.youtube.com/watch?v=dQw4w9WgXcQ[/video]\n[img=100x50]https://x.example/p.png[/img]", "https://www.youtube.com/watch?v=dQw4w9WgXcQ\n\n![](https://x.example/p.png)"];
        yield 'action of the author' => ['[me="Mira"]waves[/me]', '*Mira* waves'];
    }

    #[DataProvider('bbcode')]
    public function testBbCode(string $bbcode, string $markdown): void
    {
        self::assertSame($markdown, new MarkdownWriter()->write(new BbCodeParser()->parse($bbcode)));
    }

    public function testStoredHtmlOfOlderForums(): void
    {
        $tree = new BbCodeParser()->parse(BbCodeParser::fromStoredHtml('Tom &amp; Jerry &lt;3 &quot;hi&quot;<br />next line'));
        self::assertSame("Tom & Jerry <3 \"hi\"\nnext line", new MarkdownWriter()->write($tree));
    }

    public function testTextSmiliesOnlyWhereTheyStandAlone(): void
    {
        $tree = new BbCodeParser()->parse('Hi :) and :D but not a:)b');
        self::assertSame('Hi 🙂 and 😀 but not a:)b', new MarkdownWriter(textSmilies: MarkdownWriter::TEXT_SMILIES)->write($tree));
        self::assertSame('Hi :) and :D but not a:)b', new MarkdownWriter()->write($tree));
        // MyBB's own: shy, angry, confused, undecided, sick.
        self::assertSame('😊 😠 😕 😕 🤢 http://x.example/a:-/b', new MarkdownWriter(textSmilies: MarkdownWriter::TEXT_SMILIES)->write(new BbCodeParser()->parse(':shy: :@ :s :-/ :sick: http://x.example/a:-/b')));
    }
    public function testSmiliesOfTheOldForumsOwnStandForEmojiHere(): void
    {
        $own = [':camp_fire:' => ':camp_fire:', '(y)' => ':yes_sir:', ':D' => '🔥', '8' => ':eight:'];
        $write = static fn (string $text): string => new MarkdownWriter(textSmilies: array_map(strval(...), array_keys($own)), ownSmilies: $own)
            ->write(new BbCodeParser()->parse($text));

        self::assertSame(':camp_fire: and :yes_sir:, 🔥! :eight:', $write(':camp_fire: and (y), :D! 8'));
        // A name between colons counts anywhere, and is read here after a space; others only on their own.
        self::assertSame('Cheers :camp_fire::camp_fire:x (y)(y) x:D 88', $write('Cheers:camp_fire::camp_fire:x (y)(y) x:D 88'));
        self::assertSame('12:30: :camp_fire: \\*:camp_fire:\\* **:camp_fire:**', $write('12:30::camp_fire: *:camp_fire:* [b]:camp_fire:[/b]'));
        // Addresses and code stay as they are.
        self::assertSame("http://example.com/:camp_fire:/ `:camp_fire:`", $write('http://example.com/:camp_fire:/ [icode]:camp_fire:[/icode]'));
        // Of the emoji any board has, the names count too.
        self::assertSame('🎉', new MarkdownWriter(textSmilies: [':tada:'])->write(new BbCodeParser()->parse(':tada:')));
    }


    public function testQuotesLinkToThePostTheyQuoteAndAttachmentsAreFound(): void
    {
        $writer = new MarkdownWriter(
            static fn (int $old): ?int => $old === 7 ? 70 : null,
            static fn (array $attributes, string $filename): ?int => $filename === 'a.png' ? 5 : null,
        );
        self::assertSame("[quote=\"Anna\" post=70]\nHi\n[/quote]", $writer->write(new BbCodeParser()->parse('[quote="Anna" post_id=7]Hi[/quote]')));
        self::assertSame("[quote=\"Anna\"]\nHi\n[/quote]", $writer->write(new BbCodeParser()->parse('[quote="Anna" post_id=8]Hi[/quote]')));
        self::assertSame('See [attach=5] and missing.png', $writer->write(new BbCodeParser()->parse('See [attachment=0]a.png[/attachment] and [attachment=1]missing.png[/attachment]')));
    }

    public function testPhpbbXml(): void
    {
        $xml = '<r><QUOTE author="Mira" post_id="1"><s>[quote="Mira" post_id=1]</s>Hello <B><s>[b]</s>there<e>[/b]</e></B><e>[/quote]</e></QUOTE>' . "\n"
            . 'Text with *stars* <E>:D</E><br/>' . "\n" . '<LIST type="1"><s>[list=1]</s><LI><s>[*]</s>one</LI><LI><s>[*]</s>two</LI><e>[/list]</e></LIST>'
            . '<CODE><s>[code]</s>&lt;b&gt;[i]raw[/i]<e>[/code]</e></CODE></r>';
        self::assertTrue(S9eXmlParser::isXml($xml));
        self::assertSame(
            "[quote=\"Mira\" post=10]\nHello **there**\n[/quote]\n\nText with \\*stars\\* 😀\n\n1. one\n2. two\n\n```\n<b>[i]raw[/i]\n```",
            new MarkdownWriter(static fn (int $old): int => $old * 10)->write(new S9eXmlParser()->parse($xml)),
        );
        self::assertSame('Plain & simple', new MarkdownWriter()->write(new S9eXmlParser()->parse('<t>Plain &amp; simple</t>')));
        // A space alone between two tags is kept.
        self::assertSame('**bold** *italic*', new MarkdownWriter()->write(new S9eXmlParser()->parse('<r><B><s>[b]</s>bold<e>[/b]</e></B> <I><s>[i]</s>italic<e>[/i]</e></I></r>')));
        self::assertFalse(S9eXmlParser::isXml('[b]BBCode[/b]'));
    }
}
