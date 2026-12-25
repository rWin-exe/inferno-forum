<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\Vbulletin\VbulletinMarkup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VbulletinMarkupTest extends TestCase
{
    /** Member 5 ("Mira", here "Mira 2") and post 12 (here 120) came over. */
    private static function markup(string $address = 'https://old.example/forum'): VbulletinMarkup
    {
        return new VbulletinMarkup(
            static fn (int $post): ?int => $post === 12 ? 120 : null,
            static fn (int $member): ?string => $member === 5 ? 'Mira 2' : null,
            $address,
            [':)' => '🙂', ':mad:' => '😠', ':camp:' => ':camp:'],
            ['glow'],
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'looks' => ['[B]bold[/B], [I]it[/I], [U]under[/U], [COLOR="#ff0000"][SIZE=6]big[/SIZE][/COLOR], [GLOW=red]shiny[/GLOW]', '**bold**, *it*, under, big, shiny'];
        yield 'smilies, and one of its own' => ['Ha :mad: :) :camp:', 'Ha 😠 🙂 :camp:'];
        yield 'a quote of a post' => ["[QUOTE=Mira;12]Hello[/QUOTE]\nYes", "[quote=\"Mira\" post=120]\nHello\n[/quote]\n\nYes"];
        yield 'a quote since version 5' => ['[QUOTE=Mira;n12]Hello[/QUOTE]', "[quote=\"Mira\" post=120]\nHello\n[/quote]"];
        yield 'a quote of a post that is gone' => ['[QUOTE=Mira; J.;99]Hello[/QUOTE]', "[quote=\"Mira; J.\"]\nHello\n[/quote]"];
        yield 'a quote of somebody' => ['[QUOTE=Mira]Hello[/QUOTE]', "[quote=\"Mira\"]\nHello\n[/quote]"];
        yield 'a quote of nobody' => ['[QUOTE]Hello[/QUOTE]', "[quote]\nHello\n[/quote]"];
        yield 'members' => ['Hi [USER="5"]Mira[/USER], [MENTION=5]Mira[/MENTION] and [MENTION=9]Gone[/MENTION]', 'Hi @"Mira 2", @"Mira 2" and Gone'];
        yield 'places' => [
            '[THREAD]7[/THREAD] [THREAD=7]there[/THREAD] [POST=34]it[/POST] [NODE=9]new[/NODE] [THREAD=x]no[/THREAD]',
            'https://old.example/forum/showthread.php?t=7 [there](https://old.example/forum/showthread.php?t=7) [it](https://old.example/forum/showthread.php?p=34#post34) [new](https://old.example/forum/node/9) no',
        ];
        yield 'code' => ["[PHP]\$a[1] = '[B]';[/PHP]", "```php\n\$a[1] = '[B]';\n```"];
        yield 'text as it is' => ['[NOPARSE][B]no[/B][/NOPARSE] [PLAINTEXT][I]no[/I][/PLAINTEXT]', '\[B\]no\[/B\] \[I\]no\[/I\]'];
        yield 'lists' => ["[LIST=1]\n[*]one\n[*]two\n[/LIST]", "1. one\n2. two"];
        yield 'files of its own and others' => ['[ATTACH]7[/ATTACH] [ATTACH=CONFIG]7[/ATTACH] [ATTACH]8[/ATTACH] end', '[attach=70] [attach=70]  end'];
        yield 'files described' => ['[ATTACH=JSON]{"alt":"Tent","data-align":"none","data-attachmentid":"7"}[/ATTACH]', '[attach=70]'];
        yield 'pictures' => ['[IMG]https://x.example/a.png[/IMG]', '![](https://x.example/a.png)'];
        yield 'pictures described' => ['[IMG2=JSON]{"data-align":"none","alt":"A lake","src":"https:\/\/x.example\/a.png"}[/IMG2]', '![A lake](https://x.example/a.png)'];
        yield 'a file as a picture' => ['[IMG]https://old.example/forum/attachment.php?attachmentid=7&d=123[/IMG]', '[attach=70]'];
        yield 'a file described as a picture' => ['[IMG2=JSON]{"src":"https:\/\/old.example\/filedata\/fetch?id=7&d=123"}[/IMG2]', '[attach=70]'];
        yield 'a picture that leads to itself' => ['[URL="https://old.example/forum/attachment.php?attachmentid=7"][IMG]https://old.example/forum/attachment.php?attachmentid=7&thumb=1[/IMG][/URL]', '[attach=70]'];
        yield 'links' => ['[URL="https://x.example/a"]here[/URL] [URL]https://y.example/[/URL]', '[here](https://x.example/a) https://y.example/'];
        yield 'headings and a rule' => ["[H=1]Title[/H]\ntext\n[HR][/HR]\nend", "## Title\n\ntext\n\n---\n\nend"];
        yield 'a table' => ["[TABLE=\"width: 500\"]\n[TR]\n[TD]A[/TD]\n[TD]B[/TD]\n[/TR]\n[TR]\n[TD]1[/TD]\n[TD]2[/TD]\n[/TR]\n[/TABLE]", "| A | B |\n| --- | --- |\n| 1 | 2 |"];
        yield 'videos' => ['[VIDEO=youtube;dQw4w9WgXcQ]https://www.youtube.com/watch?v=dQw4w9WgXcQ[/VIDEO]', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'];
        yield 'a video by its number' => ['[VIDEO=youtube_share;dQw4w9WgXcQ][/VIDEO]', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'];
        yield 'a video of an add-on' => ['[ame="http://www.youtube.com/watch?v=dQw4w9WgXcQ"]A song[/ame]', 'http://www.youtube.com/watch?v=dQw4w9WgXcQ'];
        yield 'a video nobody here knows' => ['See [VIDEO=other;12]this[/VIDEO]', 'See this'];
        yield 'the picture of the signature' => ['Me [SIGPIC][/SIGPIC]', 'Me'];
        yield 'nothing' => ["  \n", ''];
    }

    #[DataProvider('texts')]
    public function testSaysTheSameInMarkdown(string $bbcode, string $markdown): void
    {
        self::assertSame($markdown, self::markup()->markdown($bbcode, [7 => 70]));
    }

    public function testQuotesInMessagesAreOfNoPost(): void
    {
        self::assertSame("[quote=\"Mira\"]\nHello\n[/quote]", self::markup()->markdown('[QUOTE=Mira;12]Hello[/QUOTE]', conversation: true));
    }

    public function testSmiliesMayHaveBeenText(): void
    {
        self::assertSame('So :mad:', self::markup()->markdown('So :mad:', smilies: false));
    }

    /** Where a forum allowed HTML, BBCode went along with it, and a line break in the text might show. */
    public function testReadsHtml(): void
    {
        self::assertSame(
            "## Rules\n\nBe **kind** and *calm*\n\n[attach=70]",
            self::markup()->markdown("<h2>Rules</h2>\n<p>Be <b>kind</b>\nand [I]calm[/I]</p>\n[ATTACH=CONFIG]7[/ATTACH] [ATTACH]8[/ATTACH]", [7 => 70], html: 'on'),
        );
        self::assertSame("one\ntwo **three**", self::markup()->markdown("one\ntwo <b>three</b>", html: 'on_nl2br'));
        self::assertSame('one two', self::markup()->markdown("one\ntwo<script>alert(1)</script>", html: 'on'));
        // Elsewhere it is text, as it is in Markdown here.
        self::assertSame('1 < 2 <b>no</b>', self::markup()->markdown('1 < 2 <b>no</b>'));
    }

    public function testWithoutAnAddressLinksAreRelative(): void
    {
        self::assertSame('[it](showthread.php?p=34#post34)', self::markup('')->markdown('[POST=34]it[/POST]'));
    }

    public function testPlainKeepsTheWords(): void
    {
        self::assertSame("Careful\nHe asked twice", self::markup()->plain("[B]Careful[/B]\n  He [I]asked[/I]   twice"));
    }
}
