<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\Invision\InvisionMarkup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InvisionMarkupTest extends TestCase
{
    private static function markup(bool $first = false, string $address = 'https://old.example/forum'): InvisionMarkup
    {
        return new InvisionMarkup(
            static fn (int $post): ?int => $post === 12 ? 1012 : null,
            static fn (int $member): ?string => $member === 3 ? 'Ada B' : null,
            $address,
            $first,
            [':)' => '🙂', ':camp:' => ':camp:'],
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'looks' => ['<p><strong>b</strong> <em>i</em> <u>u</u> <s>s</s> <span style="color:#e74c3c;">red</span></p>', '**b** *i* u ~~s~~ red'];
        yield 'paragraphs and empty ones between them' => ["<p>one</p>\n\n<p>\n\t \n</p>\n\n<p>two<br>three</p>", "one\n\ntwo\nthree"];
        yield 'a quote' => ['<blockquote class="ipsQuote" data-ipsquote="" data-ipsquote-contentapp="forums" data-ipsquote-contentcommentid="12" data-ipsquote-username="Ada"><div class="ipsQuote_citation">Ada said:</div><div class="ipsQuote_contents"><p>so</p></div></blockquote><p>Yes</p>', "[quote=\"Ada\" post=1012]\nso\n[/quote]\n\nYes"];
        yield 'a quote from the blog, whose comments have numbers of their own' => ['<blockquote class="ipsQuote" data-ipsquote-contentapp="blog" data-ipsquote-contentcommentid="12" data-ipsquote-username="Ada"><p>so</p></blockquote>', "[quote=\"Ada\"]\nso\n[/quote]"];
        yield 'a quote in a quote' => ['<blockquote class="ipsQuote" data-ipsquote-username="Ada"><blockquote class="ipsQuote" data-ipsquote-username="Bo"><p>in</p></blockquote><p>out</p></blockquote>', "[quote=\"Ada\"]\n[quote=\"Bo\"]\nin\n[/quote]\n\nout\n[/quote]"];
        yield 'a spoiler' => ['<div class="ipsSpoiler" data-ipsspoiler=""><div class="ipsSpoiler_header"><span>Mehr anzeigen</span></div><div class="ipsSpoiler_contents"><p>x</p></div></div>', "[spoiler]\nx\n[/spoiler]"];
        yield 'an older spoiler' => ['<blockquote class="ipsStyle_spoiler" data-ipsspoiler=""><p>x</p></blockquote>', "[spoiler]\nx\n[/spoiler]"];
        yield 'code' => ["<pre class=\"ipsCode prettyprint lang-php prettyprinted\"><span class=\"pln\">&lt;?php</span>\n[b]*1*</pre>", "```php\n<?php\n[b]*1*\n```"];
        yield 'members' => ['<p><a data-mentionid="3" href="<___base_url___>/profile/3-ada/">@Ada</a> and <a data-mentionid="9" href="<___base_url___>/profile/9-x/">@Gone</a></p>', '@"Ada B" and \@Gone'];
        yield 'smilies' => ['<p><img alt=":)" data-emoticon="" src="<fileStore.core_Emoticons>/emoticons/smile.png" title=":)"> <img data-emoticon="" src="x" title=":camp:"> <span class="ipsEmoji">🙂</span> :)</p>', '🙂 :camp: 🙂 :)'];
        yield 'an image that leads to its larger self' => ['<p><a class="ipsAttachLink ipsAttachLink_image" href="<fileStore.core_Attachment>/monthly/a.png"><img data-fileid="7" src="<fileStore.core_Attachment>/monthly/a.thumb.png"></a></p>', '[attach=107]'];
        yield 'an image shown late' => ['<p><img class="ipsImage" data-src="https://pictures.example/a.png" src="<___base_url___>/applications/core/interface/js/spacer.png" alt="A tent"></p>', '![A tent](https://pictures.example/a.png)'];
        yield 'an image without a number' => ['<p><img src="<fileStore.core_Attachment>/monthly/b%20c.png"></p>', '[attach=107]'];
        yield 'a file' => ['<p><a class="ipsAttachLink" href="<___base_url___>/applications/core/interface/file/attachment.php?id=7">a.pdf</a></p>', '[attach=107]'];
        yield 'a file that is gone' => ['<p><a class="ipsAttachLink" data-fileid="8" href="<___base_url___>/applications/core/interface/file/attachment.php?id=8">b.pdf</a></p>', 'b.pdf'];
        yield 'a video' => ['<div class="ipsEmbeddedVideo"><div><iframe src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?feature=oembed"></iframe></div></div>', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'];
        yield 'something from elsewhere' => ['<iframe data-embedid="a" src="<___base_url___>/index.php?app=core&amp;module=system&amp;controller=embed&amp;url=https%3A%2F%2Fx.com%2Fa%2Fstatus%2F1"></iframe>', 'https://x.com/a/status/1'];
        yield 'a topic of its own' => ['<iframe data-embedcontent="" src="<___base_url___>/topic/12-hello/?do=embed&amp;comment=34&amp;embedDo=findComment#comment-34"></iframe>', 'https://old.example/forum/topic/12-hello/?do=findComment&comment=34'];
        yield 'a link of its own, escaped' => ['<p><a href="&lt;___base_url___&gt;/topic/11-x/">see</a></p>', '[see](https://old.example/forum/topic/11-x/)'];
        yield 'BBCode, which is text' => ['<p>[b]no[/b]</p>', '\[b\]no\[/b\]'];
    }

    #[DataProvider('texts')]
    public function testWritesMarkdown(string $html, string $expected): void
    {
        self::assertSame($expected, self::markup()->markdown($html, [7 => 107, 'monthly/b c.png' => 107]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function textsOfVersion3(): iterable
    {
        yield 'a quote' => ["[quote name='Ada &amp; Co' post='12' timestamp='1300000000']<br />so[/quote]<br />Yes", "[quote=\"Ada & Co\" post=1012]\nso\n[/quote]\n\nYes"];
        yield 'a quote of version 3.4' => ["<blockquote  class='ipsBlockquote' data-author=\"Ada\" data-cid=\"12\" data-time=\"13\"><p>so</p></blockquote><p>Yes</p>", "[quote=\"Ada\" post=1012]\nso\n[/quote]\n\nYes"];
        yield 'BBCode among HTML' => ["<strong class='bbc'>b</strong> [i]i[/i] [color=red]red[/color] [url=\"http://a.example/?a=1&amp;b=2\"]link[/url]", '**b** *i* red [link](http://a.example/?a=1&b=2)'];
        yield 'smilies, typed ones too' => ["<img src='x/smile.png' class='bbc_emoticon' alt=':)' /> and :camp:", '🙂 and :camp:'];
        yield 'files' => ['[attachment=7:tent.jpg] [attachment=9:gone.jpg]', '[attach=107]'];
        yield 'code' => ['[code]&lt;b&gt; [b]x[/b]<br />two[/code]', "```\n<b> [b]x[/b]\ntwo\n```"];
        yield 'code of version 3.4' => ["<pre class='_prettyXprint _lang-css _linenums:0'>a { }</pre>", "```css\na { }\n```"];
        yield 'a spoiler' => ["<div class='bbc_spoiler'><span class='spoiler_title'>Spoiler</span> <input type='button' class='bbc_spoiler_show' value='Show' /><div class='bbc_spoiler_wrapper'><div class='bbc_spoiler_content' style=\"display:none;\">x</div></div></div>", "[spoiler]\nx\n[/spoiler]"];
        yield 'links to topics and posts' => ["[topic='5']that[/topic] [post=6]this[/post] [snapback]12[/snapback]", '[that](https://old.example/forum/index.php?showtopic=5) [this](https://old.example/forum/index.php?app=forums&module=forums&section=findpost&pid=6)'];
        yield 'a video' => ['[media]https://www.youtube.com/watch?v=dQw4w9WgXcQ&amp;t=5[/media]', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=5'];
        yield 'codes that only looked different' => ["[acronym='x']y[/acronym] [center]mid[/center] [member='Ada']", "y mid"];
    }

    #[DataProvider('textsOfVersion3')]
    public function testWritesMarkdownOfVersion3(string $html, string $expected): void
    {
        self::assertSame($expected, self::markup(first: true)->markdown($html, [7 => 107]));
    }

    public function testQuotesInConversationsAreOfNoPost(): void
    {
        self::assertSame("[quote=\"Ada\"]\nso\n[/quote]", self::markup()->markdown('<blockquote class="ipsQuote" data-ipsquote-contentcommentid="12" data-ipsquote-username="Ada"><p>so</p></blockquote>', conversation: true));
    }

    public function testLinksWithoutKnowingWhereTheForumWas(): void
    {
        self::assertSame('[see](/topic/11-x/)', self::markup(address: '')->markdown('<p><a href="<___base_url___>/topic/11-x/">see</a></p>'));
    }

    public function testTheWordsAlone(): void
    {
        self::assertSame("One & two\n\nthree", self::markup()->plain('<p><b>One</b> &amp; two</p><p>three</p>'));
    }
}
