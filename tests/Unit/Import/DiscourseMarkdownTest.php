<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\Discourse\DiscourseMarkdown;
use Inferno\Tests\Support\DiscourseFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DiscourseMarkdownTest extends TestCase
{
    /** An upload and its short address, as Discourse's own tests have them. */
    private const string SHA1 = 'bda2c513e1da04f7b4e99230851ea2aafeb8cc4e';
    private const string SHORT = 'r3AYqESanERjladb4vBB7VsMBm6';
    private const string LONG = '/uploads/default/original/2X/b/bda2c513e1da04f7b4e99230851ea2aafeb8cc4e.png';

    /** Members "jane_doe", "max" (here "Max Mustermann") and "ann.lee" were imported; topic 45's post 3 is here post 70, by Jane. */
    private static function markdown(): DiscourseMarkdown
    {
        return new DiscourseMarkdown(
            static fn (int $topic, int $number): ?array => $topic === 45 && $number === 3 ? ['id' => 70, 'username' => 'jane_doe'] : null,
            static fn (string $username): ?string => ['jane_doe' => 'jane_doe', 'max' => 'Max Mustermann', 'ann.lee' => 'ann.lee'][$username] ?? null,
        );
    }

    public function testShortUploadAddressesAreTheirSha1(): void
    {
        self::assertSame(self::SHA1, DiscourseMarkdown::sha1(self::SHORT));
        self::assertSame(self::SHA1, DiscourseMarkdown::sha1('upload://' . self::SHORT . '.png'));
        self::assertSame(self::SHA1, DiscourseMarkdown::sha1('https://forum.example/uploads/short-url/' . self::SHORT . '.png'));
        // Leading zeros are left out of the short address; one too large for a SHA-1 is none.
        self::assertSame('0000c513e1da04f7b4e99230851ea2aafeb8cc4e', DiscourseMarkdown::sha1('1Eg9p8rrCURq4T3a6iJUk0ri6'));
        foreach (['', 'abc-def', str_repeat('Z', 28), str_repeat('Z', 27)] as $invalid) {
            self::assertNull(DiscourseMarkdown::sha1($invalid), $invalid);
        }
        // What the test fixture writes is what Discourse would.
        foreach ([self::SHA1, '0000c513e1da04f7b4e99230851ea2aafeb8cc4e', sha1('x')] as $sha1) {
            self::assertSame($sha1, DiscourseMarkdown::sha1(DiscourseFixture::short($sha1)));
        }
        self::assertSame(self::SHORT, DiscourseFixture::short(self::SHA1));
    }

    public function testFindsTheUploadsAPostShows(): void
    {
        $raw = "![shot|690x388](upload://" . self::SHORT . ".png)\n[manual.pdf|attachment](upload://1Eg9p8rrCURq4T3a6iJUk0ri6.pdf) (12.5 KB)\n"
            . "![](" . self::LONG . ")\n`![](upload://abc.png)`\n```\n![](upload://def.png)\n```\n[poll]\n* ![](upload://ghi.png)\n[/poll]";
        self::assertSame([self::SHA1, '0000c513e1da04f7b4e99230851ea2aafeb8cc4e', DiscourseMarkdown::sha1('ghi')], self::markdown()->uploads($raw));
    }

    /** @return iterable<string, array{string, string}> */
    public static function posts(): iterable
    {
        yield 'Markdown stays' => ["# Title\n\n**bold** *it* ~~gone~~ `code`\n> quoted\n- a\n- b", "# Title\n\n**bold** *it* ~~gone~~ `code`\n> quoted\n- a\n- b"];
        yield 'a quote of a post that came over' => [
            "[quote=\"jane_doe, post:3, topic:45, full:true\"]\nHello\n[/quote]\nHi!",
            "[quote=\"jane_doe\" post=70]\nHello\n[/quote]\n\nHi!",
        ];
        yield 'a quote of a post that did not, by a member who did' => [
            "Before\n[quote=\"max, post:9, topic:45\"]Hello[/quote] After",
            "Before\n\n[quote=\"Max Mustermann\"]\nHello\n[/quote]\n\nAfter",
        ];
        yield 'a quote with a display name and a username' => ["[quote=\"Max M., post:9, topic:45, username:max\"]\nHi\n[/quote]", "[quote=\"Max Mustermann\"]\nHi\n[/quote]"];
        yield 'a quote of no one' => ["[quote]\nwords\n[/quote]", "[quote]\nwords\n[/quote]"];
        yield 'details are spoilers' => ["[details=\"Summary\"]\nHidden\n[/details]", "[spoiler=\"Summary\"]\nHidden\n[/spoiler]"];
        yield 'details in HTML' => ["<details>\n<summary>Title &amp; more</summary>\nHidden\n</details>", "[spoiler=\"Title & more\"]\nHidden\n[/spoiler]"];
        yield 'details open, without a title' => ["[details open]\nHidden\n[/details]", "[spoiler]\nHidden\n[/spoiler]"];
        yield 'an inline spoiler' => ['A [spoiler]secret[/spoiler] word', 'A ||secret|| word'];
        yield 'BBCode' => [
            '[b]b[/b] [i]i[/i] [s]s[/s] [u]u[/u] [color=red]red[/color] [url=https://a.example]link[/url] [url]https://b.example[/url] [img]https://c.example/x.png[/img] [email]a@b.example[/email]',
            '**b** *i* ~~s~~ u red [link](https://a.example) <https://b.example> ![](https://c.example/x.png) a@b.example',
        ];
        yield 'HTML Discourse allows' => [
            'A <b>b</b> <em>e</em> <del>d</del> <kbd>Ctrl</kbd> <a href="https://a.example" target="_blank">link</a> <img src="https://i.example/x.png" alt="x"> <span class="x">s</span><br>next <!-- note -->',
            "A **b** *e* ~~d~~ `Ctrl` [link](https://a.example) ![](https://i.example/x.png) s\nnext",
        ];
        yield 'a line break in a table stays in its row' => ["| a | b |\n|---|---|\n| one<br>two | x |", "| a | b |\n|---|---|\n| one two | x |"];
        yield 'dates' => [
            '[date=2025-01-15 time=10:00:00 timezone="Europe/Berlin"] [date=2025-02-01] [date-range from=2025-03-01T09:30:00 to=2025-03-02T18:00:00 timezone="UTC"]',
            '2025-01-15 10:00 (Europe/Berlin) 2025-02-01 2025-03-01 09:30 – 2025-03-02 18:00 (UTC)',
        ];
        yield 'emoji keep their names, skin tones go' => [':tada: :slight_smile: :+1:t3: :not_an_emoji:', ':tada: :slight_smile: :+1: :not_an_emoji:'];
        yield 'mentions by the name here' => [
            "@jane_doe, @max and @ann.lee. Not @ghost, not @team-leads, not mail@example.com.",
            '@jane_doe, @"Max Mustermann" and @ann.lee. Not \@ghost, not \@team-leads, not mail@example.com.',
        ];
        yield 'code stays as it is' => [
            "`@jane_doe [b]x[/b] :tada:`\n```\n@max [quote]\n[poll]\n```\n\n    @jane_doe <b>x</b>\n[code]\n@max <b>y</b>\n[/code]",
            "`@jane_doe [b]x[/b] :tada:`\n```\n@max [quote]\n[poll]\n```\n\n    @jane_doe <b>x</b>\n```\n@max <b>y</b>\n```",
        ];
        yield 'wraps, grids and alignment go, their content stays' => ["[wrap=foo]\nText\n[/wrap]\n[grid]\n![a](https://a.example/a.png)\n[/grid]\n[center]Mid[/center]", "Text\n\n![a](https://a.example/a.png)\n\nMid"];
        yield 'a poll that is not the thread\'s is the list of its options' => [
            "Vote:\n[poll name=second type=multiple]\n# Which one?\n* A\n* B\n[/poll]\nDone.",
            "Vote:\n\n**Which one?**\n* A\n* B\n\nDone.",
        ];
        yield 'a heading after a poll is a heading' => ["[poll name=x]\n* A\n[/poll]\n# Heading", "* A\n\n# Heading"];
    }

    #[DataProvider('posts')]
    public function testConvertsPosts(string $raw, string $expected): void
    {
        self::assertSame($expected, self::markdown()->convert($raw));
    }

    public function testTheThreadsPollIsLeftOut(): void
    {
        $raw = "Vote!\n[poll type=regular]\n# Q\n* A\n* B\n[/poll]\n[poll name=other]\n* C\n[/poll]\nBye";
        self::assertSame("Vote!\n\n* C\n\nBye", self::markdown()->convert($raw, poll: 'poll'));
        self::assertSame("Vote!\n\n**Q**\n* A\n* B\n\nBye", self::markdown()->convert($raw, poll: 'other'));
    }

    public function testUploadsAreAttachmentsOrLinks(): void
    {
        $other = '0000c513e1da04f7b4e99230851ea2aafeb8cc4e';
        $raw = '![shot|690x388](upload://' . self::SHORT . ".png)\n[manual.pdf|attachment](upload://1Eg9p8rrCURq4T3a6iJUk0ri6.pdf) (12.5 KB)\n"
            . "[gone.zip|attachment](upload://abc.zip) (3 Bytes)\n![video|video](upload://def.mp4)";
        // Brought over: attachments here (their size shows; a description goes).
        self::assertSame("[attach=5]\n[attach=6]\ngone.zip\nvideo", self::markdown()->convert($raw, [self::SHA1 => 5, $other => 6]));
        // Not brought over: links to where they are, an address on another host with its scheme.
        self::assertSame(
            "![shot](https://cdn.example/a.png)\n[manual.pdf](/uploads/default/original/1X/{$other}.pdf) (12.5 KB)\ngone.zip\nvideo",
            self::markdown()->convert($raw, [], [self::SHA1 => '//cdn.example/a.png', $other => "/uploads/default/original/1X/{$other}.pdf"]),
        );
        // A long address of an upload.
        self::assertSame('See [attach=5] and ![](https://elsewhere.example/x.png)', self::markdown()->convert('See ![](' . self::LONG . ') and ![](https://elsewhere.example/x.png)', [self::SHA1 => 5]));
    }

    public function testEmojiByNameInPlainText(): void
    {
        self::assertSame('Fine 👍 🙂 :unknown: no', DiscourseMarkdown::emojiCharacters('Fine :+1: :slight_smile:t4: :unknown: no'));
    }
}
