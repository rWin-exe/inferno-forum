<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\WordPress\WordPressMarkup;
use Inferno\Import\Wpforo\WpforoCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WpforoCodesTest extends TestCase
{
    /** Member 7 is Mira here, post 12 is 120 here, and the add-on has a file 5. */
    private static function markup(): WordPressMarkup
    {
        $codes = new WpforoCodes(
            static fn (int $member): string => $member === 7 ? 'Mira "B."' : '',
            static fn (int $file): ?array => $file === 5 ? ['address' => '//example.org/wp-content/uploads/wpforo/attachments/7/5=9-plan.pdf', 'name' => 'plan.pdf'] : null,
        );
        return new WordPressMarkup(
            static fn (string $name): ?string => $name === 'mira-b' ? 'Mira B.' : null,
            static fn (int $post): ?int => $post === 12 ? 120 : null,
            static fn (int $post): string => $post === 120 ? 'Jonas' : '',
            'wp-content/uploads',
            ['example.org'],
            $codes->asHtml(...),
            true,
        );
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function texts(): iterable
    {
        yield 'a quote' => ['[quote data-userid="7" data-postid="12"]Hello [b]you[/b][/quote]<p>Yes</p>', "[quote=\"Mira 'B.'\" post=120]\nHello \\[b\\]you\\[/b\\]\n[/quote]\n\nYes"];
        yield 'a quote of a post that is gone' => ['[quote data-userid="7" data-postid="99"]Hello[/quote]', "[quote=\"Mira 'B.'\"]\nHello\n[/quote]"];
        yield 'a quote of a guest, by the post alone' => ['[quote data-userid="0" data-postid="12"]Hello[/quote]', "[quote=\"Jonas\" post=120]\nHello\n[/quote]"];
        yield 'quotes in quotes, in paragraphs of their own' => ['<p>[quote]</p><p>a [quote]b[/quote]</p><p>[/quote]</p><p>c</p>', "[quote]\na\n\n[quote]\nb\n[/quote]\n[/quote]\n\nc"];
        yield 'a quote of version 1' => [
            '<blockquote data-userid="7" data-postid="12" data-mention="mira-b"><div class="wpforo-post-quote-head"><div class="wpforo-post-quote-author"><strong> Posted by: @mira-b </strong></div><div class="wpforo-post-quote-link"><a href="https://example.org/x">&uarr;</a></div></div><p>Hello</p></blockquote>Yes',
            "[quote=\"Mira 'B.'\" post=120]\nHello\n[/quote]\n\nYes",
        ];
        yield 'a quote with nothing said about it' => ['<blockquote><p>Hello</p></blockquote>', "[quote]\nHello\n[/quote]"];
        yield 'spoilers' => ['[spoiler title="The &quot;end&quot;"]He <b>wins</b>[/spoiler] [spoiler]x[/spoiler]', "[spoiler=\"The 'end'\"]\nHe **wins**\n[/spoiler]\n\n[spoiler]\nx\n[/spoiler]"];
        yield 'code is code' => ['<pre>[quote]</pre> <code>[spoiler]</code>', "```\n[quote]\n```\n\n`[spoiler]`"];
        yield 'a file the import has not' => ['See [attach]5, 6[/attach]', "See\n\n[plan.pdf](https://example.org/wp-content/uploads/wpforo/attachments/7/5=9-plan.pdf)"];
        yield 'a file below the text' => [
            "Look\r\n<div id=\"wpfa-9\" class=\"wpforo-attached-file\"><a class=\"wpforo-default-attachment\" href=\"//example.org/wp-content/uploads/wpforo/default_attachments/1690000000-list.txt\" target=\"_blank\" title=\"list.txt\"><i class=\"fas fa-paperclip\"></i>&nbsp;list.txt</a></div>",
            "Look\n\n[list.txt](https://example.org/wp-content/uploads/wpforo/default_attachments/1690000000-list.txt)",
        ];
        yield 'a file that was removed' => ['Look<div class="wpforo-attached-file wpfa-deleted">Attachment removed</div>', 'Look'];
        yield 'other codes are text' => ['[gallery ids="1,2"] [b]no[/b]', '\[gallery ids="1,2"\] \[b\]no\[/b\]'];
    }

    #[DataProvider('texts')]
    public function testMakesMarkdownOfWhatWpforoWrites(string $html, string $markdown): void
    {
        self::assertSame($markdown, self::markup()->markdown($html));
    }

    public function testFindsTheFilesOfAPost(): void
    {
        $html = '[attach]5[/attach]<div class="wpforo-attached-file"><a href="//example.org/wp-content/uploads/wpforo/default_attachments/1-a.jpg">a.jpg</a></div><img src="https://elsewhere.example/wp-content/uploads/b.jpg"><img src="/wp-content/uploads/2023/11/c.jpg">';
        self::assertSame(['2023/11/c.jpg', 'wpforo/attachments/7/5=9-plan.pdf', 'wpforo/default_attachments/1-a.jpg'], self::sorted(self::markup()->files($html)));
        self::assertSame("[attach=3]", self::markup()->markdown('[attach]5[/attach]', ['wpforo/attachments/7/5=9-plan.pdf' => 3]));
    }

    /**
     * @param list<string> $files
     * @return list<string>
     */
    private static function sorted(array $files): array
    {
        sort($files);
        return $files;
    }
}
