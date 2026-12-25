<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\Xenforo\XenforoMarkup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class XenforoMarkupTest extends TestCase
{
    /** Member 5 ("Mira", here "Mira 2"), post 12 (here 120) and file 7 (here 70) came over. */
    private static function markup(): XenforoMarkup
    {
        return new XenforoMarkup(
            static fn (int $post): ?int => $post === 12 ? 120 : null,
            static fn (int $file): ?int => $file === 7 ? 70 : null,
            static fn (int $member): ?string => $member === 5 ? 'Mira 2' : null,
            [':)' => '🙂', ':LOL:' => '😂', ':camp:' => ':camp:'],
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'looks' => ['[B]bold[/B], [I]it[/I], [U]under[/U], [S]gone[/S], [COLOR=rgb(1, 2, 3)][SIZE=6]big[/SIZE][/COLOR]', '**bold**, *it*, under, ~~gone~~, big'];
        yield 'smilies, and one of its own' => ['Ha :LOL: :) :camp:', 'Ha 😂 🙂 :camp:'];
        yield 'a quote of a post' => ["[QUOTE=\"Mira, post: 12, member: 5\"]\nHello\n[/QUOTE]\nYes", "[quote=\"Mira\" post=120]\nHello\n[/quote]\n\nYes"];
        yield 'a quote of a post that is gone, of XenForo 1' => ['[QUOTE="Mira, J., post: 99"]Hello[/QUOTE]', "[quote=\"Mira, J.\"]\nHello\n[/quote]"];
        yield 'a quote of nobody' => ['[QUOTE]Hello[/QUOTE]', "[quote]\nHello\n[/quote]"];
        yield 'a member' => ['Hi [USER=5]@Mira[/USER] and [USER=9]@Gone[/USER]', 'Hi @"Mira 2" and \@Gone'];
        yield 'spoilers' => ['[SPOILER="The end"]He wins[/SPOILER] [ISPOILER]she[/ISPOILER]', "[spoiler=\"The end\"]\nHe wins\n[/spoiler]\n\n ||she||"];
        yield 'code' => ["[CODE=php]\$a[1] = '[B]';[/CODE] and [ICODE]x[/ICODE]", "```php\n\$a[1] = '[B]';\n```\n\n and `x`"];
        yield 'text as it is' => ['[PLAIN][B]no[/B][/PLAIN]', '\[B\]no\[/B\]'];
        yield 'lists' => ["[LIST=1]\n[*]one\n[*]two\n[LIST]\n[*]deep\n[/LIST]\n[/LIST]", "1. one\n2. two\n   - deep"];
        yield 'files of its own and others' => ['[ATTACH type="full" alt="Tent"]7[/ATTACH] [ATTACH]8[/ATTACH] end', '[attach=70]  end'];
        yield 'pictures' => ['[IMG width="300px" alt="A lake"]https://x.example/a.png[/IMG]', '![A lake](https://x.example/a.png)'];
        yield 'links' => ['[URL=\'https://x.example/a\']here[/URL] [URL unfurl="true"]https://y.example/[/URL]', '[here](https://x.example/a) https://y.example/'];
        yield 'headings and a rule' => ["[HEADING=1]Title[/HEADING]\ntext\n[HR][/HR]\nend", "## Title\n\ntext\n\n---\n\nend"];
        yield 'a table' => ["[TABLE]\n[TR]\n[TH]A[/TH]\n[TH]B[/TH]\n[/TR]\n[TR]\n[TD]1[/TD]\n[TD]2[/TD]\n[/TR]\n[/TABLE]", "| A | B |\n| --- | --- |\n| 1 | 2 |"];
        yield 'videos' => ['[MEDIA=youtube]dQw4w9WgXcQ:90[/MEDIA]', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=90'];
        yield 'songs' => ['[MEDIA=spotify]track:4uLU6hMCjMI75M1A2tKUQC[/MEDIA]', 'https://open.spotify.com/track/4uLU6hMCjMI75M1A2tKUQC'];
        yield 'a video by its number' => ['[MEDIA=twitch]12345[/MEDIA]', 'https://www.twitch.tv/videos/12345'];
        yield 'media with an address' => ['[MEDIA=other]https://x.example/v[/MEDIA]', 'https://x.example/v'];
        yield 'media nobody here knows' => ['See [MEDIA=tiktok]712[/MEDIA]', 'See tiktok: 712'];
    }

    #[DataProvider('texts')]
    public function testSaysTheSameInMarkdown(string $bbcode, string $markdown): void
    {
        self::assertSame($markdown, self::markup()->markdown($bbcode));
    }

    public function testQuotesInConversationsAreOfNoPost(): void
    {
        self::assertSame("[quote=\"Mira\"]\nHello\n[/quote]", self::markup()->markdown('[QUOTE="Mira, convMessage: 12, member: 5"]Hello[/QUOTE]', conversation: true));
    }

    public function testPlainKeepsTheWords(): void
    {
        self::assertSame("Tents and\nstars", self::markup()->plain("[B]Tents[/B]  and\n[I]stars[/I]"));
    }
}
