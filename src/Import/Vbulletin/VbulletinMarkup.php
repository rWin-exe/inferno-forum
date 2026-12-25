<?php

declare(strict_types=1);

namespace Inferno\Import\Vbulletin;

use Closure;
use Inferno\Import\Markup\BbCodeParser;
use Inferno\Import\Markup\CodesInHtml;
use Inferno\Import\Markup\HtmlParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\MarkupNode;
use Inferno\Support\Value;

/**
 * vBulletin's BBCode as the board's Markdown. Its own are quotes that name
 * the post ("Mira;12", since version 5 "Mira;n12"), files by their number or
 * by a description in JSON, videos by the name of a site and the number
 * there, mentions, and links to threads and posts by number. Where a forum
 * allowed it, a text may be HTML with BBCode among it.
 */
final readonly class VbulletinMarkup
{
    private const array TAGS = ['user', 'mention', 'thread', 'post', 'node', 'sigpic', 'h', 'img2', 'plaintext', 'ame', 'samp', 'page', 'prbreak'];

    /** What an image's address becomes in HTML: a file, by its number here. */
    private const string FILE = 'attachment:';

    /** Where the videos of some sites are found, for texts without their address. */
    private const array SITES = [
        'youtube' => 'https://www.youtube.com/watch?v=', 'youtube_share' => 'https://www.youtube.com/watch?v=', 'vimeo' => 'https://vimeo.com/', 'dailymotion' => 'https://www.dailymotion.com/video/',
        'facebook' => 'https://www.facebook.com/video.php?v=', 'twitch_tv' => 'https://www.twitch.tv/', 'soundcloud' => 'https://soundcloud.com/',
    ];

    private const string FILE_ADDRESS = '~(?:attachment\.php\?(?:[^\s"\]]*&(?:amp;)?)?attachmentid=|filedata/fetch\?(?:[^\s"\]]*&(?:amp;)?)?id=)(\d{1,18})~i';

    /**
     * @param Closure(int): ?int $post a post there => here
     * @param Closure(int): ?string $member a member there => their name here
     * @param string $address where the forum was, without a slash at its end; '' when nobody knows
     * @param array<string, string> $smilies as for MarkdownWriter
     * @param list<string> $codes BBCode the forum's administrators had added; its text stays
     */
    public function __construct(
        private Closure $post,
        private Closure $member,
        private string $address,
        private array $smilies,
        private array $codes = [],
    ) {
    }

    /**
     * @param array<int, int> $files the files of the post or message, by the numbers its text calls them => here
     * @param bool $smilies whether typed smilies showed as pictures
     * @param 'off'|'on'|'on_nl2br' $html whether the text is HTML, and if so, whether its line breaks show
     * @param bool $conversation whether it is a message, whose quotes are of other messages, not posts
     */
    public function markdown(string $text, array $files = [], bool $smilies = true, string $html = 'off', bool $conversation = false): string
    {
        return trim($text) === '' ? '' : new MarkdownWriter(
            quotedPost: $conversation ? null : $this->post,
            attachment: static fn (array $attributes, string $words): ?int => (int) ($attributes['id'] ?? 0) ?: null,
            textSmilies: $smilies ? array_keys($this->smilies) : [],
            member: fn (string $id, string $name): ?string => ctype_digit($id) ? ($this->member)((int) $id) : null,
            ownSmilies: $this->smilies,
        )->write($this->resolved($this->tree($text, $files, $html), $files));
    }

    /** The words alone, in their lines. */
    public function plain(string $text): string
    {
        return trim(preg_replace(['/[ \t]+/', '/ ?\n ?/', '/\n{3,}/'], [' ', "\n", "\n\n"], $this->tree($text, [], 'off')->text()) ?? '');
    }

    /**
     * @param array<int, int> $files
     */
    private function tree(string $text, array $files, string $html): MarkupNode
    {
        if ($html === 'off') {
            return new BbCodeParser([...self::TAGS, ...$this->codes])->parse(preg_replace('~\[(/?)plaintext\]~i', '[$1noparse]', $text) ?? $text);
        }
        $text = CodesInHtml::outsideCode($text, static function (string $part) use ($files): string {
            $part = preg_replace_callback('~\[attach\b[^\]\n]*\](.*?)\[/attach\]~is', static function (array $m) use ($files): string {
                $file = $files[self::number($m[1])] ?? null;
                return $file === null ? '' : '<img src="' . self::FILE . $file . '">';
            }, $part) ?? $part;
            return CodesInHtml::asHtml($part);
        });
        return new HtmlParser(breaks: $html === 'on_nl2br')->parse($text);
    }

    /**
     * @param array<int, int> $files
     */
    private function resolved(MarkupNode $node, array $files): MarkupNode
    {
        $default = $node->attribute('default');
        $own = match ($node->tag) {
            'quote' => new MarkupNode('quote', self::quoted($node->attribute('author', 'default')), $node->source),
            'user', 'mention' => new MarkupNode('member', ['default' => $default], $node->source),
            'h' => new MarkupNode('heading', [], $node->source),
            'samp' => new MarkupNode('c', [], $node->source),
            default => null,
        };
        // Those that say all in themselves.
        $whole = match ($node->tag) {
            'attach', 'attachment' => self::file($files[self::number($node->text())] ?? null),
            'img' => $this->image($node, $files),
            'img2' => $this->described($node, $files),
            'video', 'ame' => $this->video($node, strtolower($default)),
            'thread', 'post', 'node' => $this->place($node, $default),
            // A picture in the signature that members kept elsewhere, and marks for articles.
            'sigpic', 'prbreak' => new MarkupNode(),
            'url' => $this->linked($node, $files),
            default => null,
        };
        if ($whole !== null) {
            return $whole;
        }
        $copy = $own ?? new MarkupNode($node->tag, $node->attributes, $node->source);
        foreach ($node->children as $child) {
            $copy->append(is_string($child) ? $child : $this->resolved($child, $files));
        }
        return $copy;
    }

    /** The number of a file: as it stands, or in JSON that also says how to show it. */
    private static function number(string $text): int
    {
        $text = trim($text);
        if (str_starts_with($text, '{')) {
            return (int) Value::string(Value::array(json_decode($text, true))['data-attachmentid'] ?? '');
        }
        return ctype_digit($text) ? (int) $text : 0;
    }

    /** A file here; of one that is gone, its number would say nothing. */
    private static function file(?int $file): MarkupNode
    {
        return $file === null ? new MarkupNode() : new MarkupNode('attachment', ['id' => (string) $file]);
    }

    /**
     * @param array<int, int> $files
     */
    private function image(MarkupNode $node, array $files): ?MarkupNode
    {
        $source = trim($node->attribute('src')) ?: trim($node->text());
        if (str_starts_with($source, self::FILE)) {
            return self::file((int) substr($source, strlen(self::FILE)));
        }
        $file = preg_match(self::FILE_ADDRESS, $source, $m) === 1 ? $files[(int) $m[1]] ?? null : null;
        return $file !== null ? self::file($file) : null;
    }

    /**
     * An image version 5 describes in JSON.
     *
     * @param array<int, int> $files
     */
    private function described(MarkupNode $node, array $files): MarkupNode
    {
        $said = Value::array(json_decode(trim($node->text()), true));
        $source = Value::string($said['src'] ?? '') ?: trim($node->text());
        $image = new MarkupNode('img', ['src' => rawurldecode($source), 'alt' => Value::string($said['alt'] ?? '')], $node->source);
        return $this->image($image, $files) ?? $image;
    }

    /**
     * An image that leads to its larger self is one image.
     *
     * @param array<int, int> $files
     */
    private function linked(MarkupNode $node, array $files): ?MarkupNode
    {
        $file = preg_match(self::FILE_ADDRESS, $node->attribute('default') ?: $node->text(), $m) === 1 ? $files[(int) $m[1]] ?? null : null;
        $inside = array_values(array_filter($node->children, static fn (MarkupNode|string $child): bool => !is_string($child) || trim($child) !== ''));
        return $file !== null && count($inside) === 1 && $inside[0] instanceof MarkupNode && in_array($inside[0]->tag, ['img', 'attach'], true) ? self::file($file) : null;
    }

    /** A video says where it is; if not, its site and number do ("youtube;dQw4w9WgXcQ"). */
    private function video(MarkupNode $node, string $site): MarkupNode
    {
        $default = $node->attribute('default');
        $address = array_find([trim($node->text()), $default], static fn (string $text): bool => preg_match('~^https?://\S+$~i', $text) === 1);
        if ($address === null && preg_match('/^([a-z_]+);([\w.\/-]+)$/i', $default, $m) === 1 && isset(self::SITES[strtolower($m[1])])) {
            $address = self::SITES[strtolower($m[1])] . $m[2];
        }
        if ($address !== null) {
            return new MarkupNode('media', ['url' => $address], $node->source);
        }
        $words = new MarkupNode();
        $words->append(trim($node->text()));
        return $words;
    }

    /** A link to a thread or post by its number, which its old address leads to here. */
    private function place(MarkupNode $node, string $number): MarkupNode
    {
        $text = trim($node->text());
        $number = ctype_digit($number) ? $number : (ctype_digit($text) ? $text : '');
        if ($number === '') {
            $words = new MarkupNode();
            $words->append($node->text());
            return $words;
        }
        $address = ($this->address !== '' ? "{$this->address}/" : '') . match ($node->tag) {
            'thread' => "showthread.php?t={$number}",
            'node' => "node/{$number}",
            default => "showthread.php?p={$number}#post{$number}",
        };
        $link = new MarkupNode('url', ['default' => $address], $node->source);
        $link->append($text === $number || $text === '' ? $address : $text);
        return $link;
    }

    /**
     * "Mira;12", or "Mira;n12" since version 5.
     *
     * @return array<string, string>
     */
    private static function quoted(string $of): array
    {
        return preg_match('/^(.*);n?(\d{1,18})$/s', trim($of), $m) === 1 ? ['author' => trim($m[1]), 'post' => $m[2]] : ['author' => trim($of)];
    }
}
