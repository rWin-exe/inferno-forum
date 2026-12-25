<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Import;

use Inferno\Import\Flarum\FlarumMarkup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FlarumMarkupTest extends TestCase
{
    private const string FILE = 'https://f.example/assets/files/2024-01-15/a%20b.png';

    /** Members 2 ("jane_doe") and 3 ("Max Mustermann") were imported; posts 7 (by Jane, here 70) and 8 (here 80). */
    private static function markup(): FlarumMarkup
    {
        return new FlarumMarkup(
            static fn (int $id): ?string => [2 => 'jane_doe', 3 => 'Max Mustermann'][$id] ?? null,
            static fn (int $id): ?array => match ($id) {
                7 => ['id' => 70, 'username' => 'jane_doe'],
                8 => ['id' => 80, 'username' => 'Max Mustermann'],
                default => null,
            },
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function stored(): iterable
    {
        yield 'plain text' => ['<t>Just *words* &amp; more</t>', 'Just \*words\* & more'];
        yield 'text before Flarum stored XML' => ['Old **text**', 'Old \*\*text\*\*'];
        yield 'Markdown' => [
            '<r><H2><s>## </s>Title</H2>' . "\n" . '<p><STRONG><s>**</s>bold<e>**</e></STRONG> <EM><s>_</s>it<e>_</e></EM> <DEL><s>~~</s>gone<e>~~</e></DEL> <C><s>`</s>code<e>`</e></C></p></r>',
            "## Title\n\n**bold** *it* ~~gone~~ `code`",
        ];
        yield 'smaller headings are the smallest here' => ['<r><H6><s>###### </s>Small</H6></r>', '### Small'];
        yield 'member mention, by the name here' => ['<r><p>Hi <USERMENTION displayname="Jane D." id="2">@"Jane D."#2</USERMENTION>!</p></r>', 'Hi @jane_doe!'];
        yield 'mention of a name with a space' => ['<r><p><USERMENTION displayname="Max" id="3">@"Max"#3</USERMENTION></p></r>', '@"Max Mustermann"'];
        yield 'mention of a member who was not imported' => ['<r><p><USERMENTION displayname="Gone" id="9">@"Gone"#9</USERMENTION> hi</p></r>', '\@Gone hi'];
        yield 'reply to a post links to it under its name here' => [
            '<r><p><POSTMENTION discussionid="1" displayname="Max" id="8" number="2">@"Max"#p8</POSTMENTION> agreed</p></r>',
            '[@Max Mustermann](/posts/80) agreed',
        ];
        yield 'reply to a post that was not imported' => ['<r><p><POSTMENTION discussionid="1" displayname="Old" id="99" number="3">@"Old"#p99</POSTMENTION> yes</p></r>', '\@Old yes'];
        yield 'group and tag mentions are their names' => [
            '<r><p><GROUPMENTION groupname="Mods" id="4">@"Mods"#g4</GROUPMENTION> see <TAGMENTION id="6" slug="php" tagname="PHP">#php</TAGMENTION></p></r>',
            '\@Mods see #PHP',
        ];
        yield 'emoji by their code points' => ['<r><p>Hi <EMOJI seq="1f642">:)</EMOJI> <EMOJI seq="1f468-200d-1f4bb">:technologist:</EMOJI></p></r>', 'Hi 🙂 👨‍💻'];
        yield 'emoji typed as the character' => ['<r><p><EMOJI seq="2764">❤</EMOJI></p></r>', '❤'];
        yield 'emoji with code points out of range keep their text' => ['<r><p><EMOJI seq="d800">:x:</EMOJI> <EMOJI seq="110000">:y:</EMOJI></p></r>', ':x: :y:'];
        yield 'inline spoiler' => ['<r><p>It was <ISPOILER><s>&gt;!</s>him<e>!&lt;</e></ISPOILER>.</p></r>', 'It was ||him||.'];
        yield 'spoiler block' => ['<r><SPOILER><s>[spoiler]</s><p>Ending</p><e>[/spoiler]</e></SPOILER></r>', "[spoiler]\nEnding\n[/spoiler]"];
        yield 'code block with its language' => ['<r><CODE lang="js"><s>```js</s><i>' . "\n" . '</i>a &lt; b<i>' . "\n" . '</i><e>```</e></CODE></r>', "```js\na < b\n```"];
        yield 'link and autolink' => [
            '<r><p><URL url="https://x.example/a?b=1&amp;c=2"><s>[</s>link<e>](https://x.example/a?b=1&amp;c=2)</e></URL> <URL url="https://y.example">https://y.example</URL></p></r>',
            '[link](https://x.example/a?b=1&c=2) https://y.example',
        ];
        yield 'unsafe link keeps its text' => ['<r><p><URL url="javascript:alert(1)"><s>[</s>click<e>](javascript:alert(1))</e></URL></p></r>', 'click'];
        yield 'colour and size have no words in Markdown' => ['<r><p><COLOR color="red"><s>[color=red]</s>red<e>[/color]</e></COLOR> <SIZE size="20"><s>[size=20]</s>big<e>[/size]</e></SIZE></p></r>', 'red big'];
        yield 'quote and list' => [
            '<r><QUOTE><i>&gt; </i><p>Quoted</p></QUOTE>' . "\n" . '<LIST><LI><s>- </s>one</LI>' . "\n" . '<LI><s>- </s>two</LI></LIST></r>',
            "[quote]\nQuoted\n[/quote]\n\n- one\n- two",
        ];
        yield 'BBCode quote naming its author' => ['<r><QUOTE author="Anna"><s>[quote=Anna]</s>Hello<e>[/quote]</e></QUOTE></r>', "[quote=\"Anna\"]\nHello\n[/quote]"];
        yield "a file of fof/upload's that was not brought over links to where it was" => [
            '<r><p><UPL-IMAGE-PREVIEW url="' . self::FILE . '" uuid="u-1">[upl-image-preview uuid=u-1 url=' . self::FILE . ']</UPL-IMAGE-PREVIEW>'
            . ' <UPL-FILE size="1 KB" uuid="u-2"><s>[upl-file uuid=u-2 size=1 KB]</s>notes.txt<e>[/upl-file]</e></UPL-FILE></p></r>',
            '![](https://f.example/assets/files/2024-01-15/a%20b.png) notes.txt',
        ];
        yield 'text preview of a file' => [
            '<r><p><UPL-TEXT-PREVIEW url="https://f.example/assets/files/x/log.txt" uuid="u-3" has_snippet="true" snippet="aGk="><s>[upl-text-preview]</s>log.txt<e>[/upl-text-preview]</e></UPL-TEXT-PREVIEW></p></r>',
            '[log.txt](https://f.example/assets/files/x/log.txt)',
        ];
    }

    #[DataProvider('stored')]
    public function testConvertsStoredText(string $stored, string $markdown): void
    {
        $markup = self::markup();
        self::assertSame($markdown, $markup->write($markup->parse($stored)));
    }

    public function testFindsTheFilesATextShows(): void
    {
        $markup = self::markup();
        $tree = $markup->parse(
            '<r><p><UPL-IMAGE-PREVIEW url="' . self::FILE . '" uuid="u-1">x</UPL-IMAGE-PREVIEW>'
            . '<QUOTE><p><IMG src="https://f.example/assets/files/2024-02-01/shot.png"><s>![</s><e>](x)</e></IMG></p></QUOTE>'
            . '<URL url="https://f.example/assets/files/2024-02-01/doc.pdf?download=1"><s>[</s>doc<e>](x)</e></URL>'
            . '<UPL-FILE uuid="u-2"><s>[upl-file]</s>n.txt<e>[/upl-file]</e></UPL-FILE>'
            . '<IMG src="https://elsewhere.example/p.png"><s>![</s><e>](x)</e></IMG></p></r>',
        );
        self::assertSame(
            ['uuid:u-1', 'path:2024-01-15/a b.png', 'path:2024-02-01/shot.png', 'path:2024-02-01/doc.pdf', 'uuid:u-2'],
            $markup->uploads($tree),
        );

        // Files brought over are attachments, by their id or their address; one not brought over links to where it was.
        self::assertSame(
            '[attach=11]' . "\n\n" . '[quote]' . "\n" . '[attach=12]' . "\n" . '[/quote]' . "\n\n" . '[attach=13][n.txt](https://f.example/files/n.txt)![](https://elsewhere.example/p.png)',
            $markup->write($tree, ['uuid:u-1' => 11, 'path:2024-02-01/shot.png' => 12, 'path:2024-02-01/doc.pdf' => 13], ['uuid:u-2' => 'https://f.example/files/n.txt']),
        );
    }

    public function testPlainWordsOfABio(): void
    {
        self::assertSame('Max from Berlin', self::markup()->plain('<r><p>Max   from <STRONG><s>**</s>Berlin<e>**</e></STRONG></p></r>'));
        self::assertSame('Just text', self::markup()->plain('Just text'));
    }
}
