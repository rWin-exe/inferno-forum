<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\Woltlab\WoltlabMarkup;
use Inferno\Import\Woltlab\WoltlabText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WoltlabMarkupTest extends TestCase
{
    private static function markup(string $address = 'https://www.old.example/forum'): WoltlabMarkup
    {
        return new WoltlabMarkup(
            static fn (int $post): ?int => $post === 34 ? 1034 : null,
            static fn (int $member): ?string => $member === 3 ? 'Mira K' : null,
            $address,
            [':)' => '🙂', '^^' => '😄', ':camp:' => ':camp:'],
            ['box'],
        );
    }

    /** @param list<string|int|bool> $values */
    private static function code(string $name, array $values, string $text = ''): string
    {
        return "<woltlab-metacode data-name=\"{$name}\"" . ($values === [] ? '' : ' data-attributes="' . base64_encode((string) json_encode($values)) . '"') . ">{$text}</woltlab-metacode>";
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'looks' => ['<p><strong>b</strong> <em>i</em> <u>u</u> ' . self::code('s', [], 's') . ' ' . self::code('color', ['#ff0000'], 'red') . ' ' . self::code('sup', [], 'up') . ' <mark class="marker-warning">m</mark></p>', '**b** *i* u ~~s~~ red up m'];
        yield 'paragraphs and empty lines' => ['<p>one</p><p><br></p><p>two<br>three</p>', "one\n\ntwo\nthree"];
        yield 'a heading, a list and a line' => ['<h2>Tents</h2><ul><li>one</li><li>two<ul><li>three</li></ul></li></ul><ol><li>four</li></ol><hr>', "## Tents\n\n- one\n- two\n  - three\n\n1. four\n\n---"];
        yield 'a quote' => ['<woltlab-quote data-author="Mira K" data-link="https://old.example/forum/thread/12-tents/?postID=34#post34"><p>so</p></woltlab-quote><p>Yes</p>', "[quote=\"Mira K\" post=1034]\nso\n[/quote]\n\nYes"];
        yield 'a quote by an address without the server' => ['<woltlab-quote data-author="Mira" data-link="index.php?thread/12-tents/&amp;postID=34#post34"><p>so</p></woltlab-quote>', "[quote=\"Mira\" post=1034]\nso\n[/quote]"];
        yield 'a quote from another forum' => ['<woltlab-quote data-author="Ada" data-link="https://other.example/forum/thread/12-x/?postID=34#post34"><p>so</p></woltlab-quote>', "[quote=\"Ada\"]\nso\n[/quote]"];
        yield 'a quote in a quote' => ['<woltlab-quote data-author="Ada" data-link=""><woltlab-quote data-author="" data-link=""><p>in</p></woltlab-quote><p>out</p></woltlab-quote>', "[quote=\"Ada\"]\n[quote]\nin\n[/quote]\n\nout\n[/quote]"];
        yield 'spoilers' => ['<woltlab-spoiler data-label="The end"><p>x</p></woltlab-spoiler><woltlab-spoiler data-label=""><p>y</p></woltlab-spoiler>', "[spoiler=\"The end\"]\nx\n[/spoiler]\n\n[spoiler]\ny\n[/spoiler]"];
        yield 'code' => ["<pre data-file=\"config.php\" data-highlighter=\"php\" data-line=\"1\">&lt;?php\n[b]*1*</pre><p>and <kbd>a*b</kbd></p>", "config.php\n\n```php\n<?php\n[b]*1*\n```\n\nand `a*b`"];
        yield 'HTML an administrator wrote' => ['<pre class="woltlabHtml">&lt;p&gt;Hi &lt;b&gt;you&lt;/b&gt;&lt;script&gt;alert(1)&lt;/script&gt;&lt;/p&gt;</pre>', 'Hi **you**'];
        yield 'members and groups' => ['<p>' . self::code('user', ['3'], 'Mira') . ', ' . self::code('user', ['9'], 'Gone') . ' and ' . self::code('group', ['4'], 'Team') . '</p>', '@"Mira K", \@Gone and \@Team'];
        yield 'smilies' => ['<p><img src="https://old.example/images/smilies/emojione/263a.png" alt=":)" class="smiley" height="23"> <img alt=":camp:" class="smiley" src="x"> :)</p>', '🙂 :camp: :)'];
        yield 'files' => ['<p>' . self::code('attach', [7, 'left', true]) . self::code('attach', ['8', 'none', false]) . ' after</p>', "[attach=107] after"];
        yield 'files in the editor' => ['<figure class="image"><img class="woltlabAttachment" data-attachment-id="7" src="x"></figure><p><img class="woltlabAttachment" data-attachment-id="8" src="y"> x</p>', "[attach=107]\n\nx"];
        yield 'a video' => ['<p>' . self::code('media', ['https://www.youtube.com/watch?v=dQw4w9WgXcQ']) . '</p>', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'];
        yield 'a video by its text' => [self::code('media', [], 'https://vimeo.com/1'), 'https://vimeo.com/1'];
        yield 'addresses' => ['<p>' . self::code('email', ['mira@old.example']) . ' ' . self::code('url', ['https://a.example/'], 'there') . ' <a href="https://b.example/">b</a> ' . self::code('wsp', [4, 'Our rules']) . self::code('wsa', [5]) . '</p>', 'mira@old.example [there](https://a.example/) [b](https://b.example/) Our rules'];
        yield 'an image' => ['<p><img src="https://pictures.example/a.png" class="messageFloatObjectLeft"></p>', '![](https://pictures.example/a.png)'];
        yield 'a table' => ['<table><tbody><tr><td>a</td><td>b</td></tr><tr><td>1</td><td>2</td></tr></tbody></table>', "| a | b |\n| --- | --- |\n| 1 | 2 |"];
        yield 'BBCode, which is text' => ['<p>[b]no[/b]</p>', '\[b\]no\[/b\]'];
        yield 'values that are none' => ['<p><woltlab-metacode data-name="attach" data-attributes="%%%"></woltlab-metacode><woltlab-metacode data-name="user" data-attributes="eyJhIjoxfQ==">Ada</woltlab-metacode></p>', '\@Ada'];
    }

    #[DataProvider('texts')]
    public function testReadsWhatTheEditorWrites(string $html, string $expected): void
    {
        self::assertSame($expected, self::markup()->markdown(WoltlabText::edited($html), [7 => 107]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function codes(): iterable
    {
        yield 'looks' => ["[b]b[/b] [size=18]big[/size] [color=#ff0000]red[/color] [align=center]mid[/align]\nnext", "**b** big red\nmid\n\nnext"];
        yield 'a quote' => ["[quote='Mira K',https://old.example/forum/index.php/Thread/12-Tents/?postID=34#post34]so[/quote]Yes", "[quote=\"Mira K\" post=1034]\nso\n[/quote]\n\nYes"];
        yield 'a quote of version 3, with an apostrophe' => ["[quote='D\\'Arc','index.php?page=Thread&postID=34#post34']so[/quote]", "[quote=\"D'Arc\" post=1034]\nso\n[/quote]"];
        yield 'a quote without a name' => ['[quote]so[/quote]', "[quote]\nso\n[/quote]"];
        yield 'a quote of version 2' => ["[quote][i]Original von Mira[/i]\nso[/quote]\nYes", "[quote=\"Mira\"]\nso\n[/quote]\n\nYes"];
        yield 'one that leads to the post' => ['[quote][url=http://old.example/forum/thread.php?postid=34#post34][i]Originally posted by Mira[/i][/url] so[/quote]', "[quote=\"Mira\" post=1034]\n so\n[/quote]"];
        yield 'files' => ["[attach=7,'left'][/attach] and [attach]7[/attach], [attach=8]", '[attach=107] and [attach=107],'];
        yield 'an image' => ["[img='http://pictures.example/a.png',right][/img] [img]http://pictures.example/b.png[/img]", '![](http://pictures.example/a.png) ![](http://pictures.example/b.png)'];
        yield 'code' => ["[code=php,3]a[b]c[/b][/code][java=1]int i;[/java][mysql]SELECT 1[/mysql][code=5]x[/code][code]y[/code]", "```php\na[b]c[/b]\n```\n\n```java\nint i;\n```\n\n```sql\nSELECT 1\n```\n\n```\nx\n```\n\n```\ny\n```"];
        yield 'words of code' => ['[tt]a*b[/tt]', '`a*b`'];
        yield 'videos' => ["[media]https://vimeo.com/1[/media][youtube]dQw4w9WgXcQ[/youtube][youtube='https://www.youtube.com/watch?v=aaaaaaaaaaa',425,350][/youtube][clipfish]http://www.clipfish.de/video/1/[/clipfish]", "https://vimeo.com/1\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n\nhttps://www.youtube.com/watch?v=aaaaaaaaaaa\n\nhttp://www.clipfish.de/video/1/"];
        yield 'members and groups' => ["[user='3']Mira[/user] [user='9']Gone[/user] [group=4]Team[/group] [url='index.php?page=User&userID=3']her page[/url]", '@"Mira K" \@Gone \@Team [her page](https://www.old.example/forum/index.php?page=User&userID=3)'];
        yield 'a spoiler' => ["[spoiler='The end']x[/spoiler]", "[spoiler=\"The end\"]\nx\n[/spoiler]"];
        yield 'a list' => ["[list=1]\n[*]one\n[*]two\n[/list]", "1. one\n2. two"];
        yield 'a table' => ["[table]\n[tr][td]a[/td][td]b[/td][/tr]\n[tr][td]1[/td][td]2[/td][/tr]\n[/table]", "| a | b |\n| --- | --- |\n| 1 | 2 |"];
        yield 'smilies' => ['Hi :) ^^ :camp:', 'Hi 🙂 😄 :camp:'];
        yield 'what administrators had added' => ['[box]in it[/box] [nobody]x[/nobody]', 'in it \[nobody\]x\[/nobody\]'];
        yield 'HTML, which is text' => ['<b>no</b>', '<b>no</b>'];
    }

    #[DataProvider('codes')]
    public function testReadsBbcode(string $text, string $expected): void
    {
        self::assertSame($expected, self::markup()->markdown(new WoltlabText($text), [7 => 107]));
    }

    public function testReadsHtmlSomebodyWroteThemselves(): void
    {
        $html = "<b>b</b> [i]i[/i]\nnext [attach=7][/attach] [quote='Mira',index.php/Thread/12/?postID=34#post34]so[/quote][php]<?php \$a = '[b]';[/php][media]https://vimeo.com/1[/media] :)";
        self::assertSame(
            "**b** *i*\nnext [attach=107]\n\n[quote=\"Mira\" post=1034]\nso\n[/quote]\n\n```php\n<?php \$a = '[b]';\n```\n\nhttps://vimeo.com/1\n\n🙂",
            self::markup()->markdown(new WoltlabText($html, isHtml: true), [7 => 107]),
        );
        self::assertSame('one two', self::markup()->markdown(new WoltlabText("<p>one\ntwo</p>", isHtml: true)), 'Their paragraphs, not the lines of the source.');
    }

    public function testPlainWordsAndTextWithoutCodes(): void
    {
        self::assertSame("Hiker & cook\nsince 1990", self::markup()->plain(WoltlabText::edited('<p><strong>Hiker</strong> &amp; cook<br>since 1990</p>')));
        self::assertSame('Hiker', self::markup()->plain(new WoltlabText('[b]Hiker[/b]')));
        self::assertSame('\[b\]no\[/b\] 🙂', self::markup()->markdown(new WoltlabText('[b]no[/b] :)', hasCodes: false)));
        self::assertSame('no :)', self::markup()->markdown(new WoltlabText('no :)', hasSmilies: false)));
        self::assertSame('', self::markup()->markdown(new WoltlabText(" \n")));
        // Without the old address, an address says nothing about whose post it is; the number decides.
        self::assertSame("[quote=\"Mira\" post=1034]\nso\n[/quote]", self::markup('')->markdown(new WoltlabText("[quote='Mira','http://somewhere.example/?postID=34']so[/quote]")));
    }
}
