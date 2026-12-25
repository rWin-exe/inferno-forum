<?php

declare(strict_types=1);

namespace Inferno\Import\WordPress;

use Closure;
use Inferno\Import\Markup\CodesInHtml;
use Inferno\Import\Markup\HtmlParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\MarkupNode;

/**
 * The texts of WordPress's forums as the board's Markdown. They are HTML of
 * a few kinds, and blank lines are its paragraphs, as WordPress shows them.
 * What stands in square brackets is text, unless the forum or a plugin made
 * something of it.
 */
final class WordPressMarkup
{
    /** What WordPress made of the smilies people typed, unless its administrators did not want that. */
    private const array SMILIES = [
        ':)' => '🙂', ':-)' => '🙂', ':(' => '🙁', ':-(' => '🙁', ';)' => '😉', ';-)' => '😉', ':D' => '😀', ':-D' => '😀', ':P' => '😛', ':-P' => '😛', ':o' => '😮', ':-o' => '😮',
        ':x' => '😡', ':-x' => '😡', ':|' => '😐', ':-|' => '😐', ':?' => '😕', ':-?' => '😕', '8-)' => '😎', '8-O' => '😯', '8O' => '😯',
        ':smile:' => '🙂', ':sad:' => '🙁', ':wink:' => '😉', ':grin:' => '😀', ':razz:' => '😛', ':eek:' => '😮', ':mad:' => '😡', ':neutral:' => '😐', ':???:' => '😕', ':cool:' => '😎', ':shock:' => '😯',
        ':lol:' => '😆', ':cry:' => '😥', ':oops:' => '😳', ':roll:' => '🙄', ':twisted:' => '😈', ':evil:' => '👿', ':idea:' => '💡', ':arrow:' => '➡️', ':!:' => '❗', ':?:' => '❓', ':mrgreen:' => '😁',
    ];

    /** Members named in a text. */
    private const string MENTION = '/(?<=^|[\s(\[{<>"\'*~!?,;:])@([0-9a-z][0-9a-z_-]{0,59})/i';

    /** @var array<string, string|null> members looked up: as addresses name them => their name here */
    private array $names = [];
    private readonly MarkdownWriter $writer;

    /**
     * @param Closure(string): ?string $member a member, as addresses name them there => their name here
     * @param Closure(int): ?int $post a topic or reply there => the post here
     * @param Closure(int): string $author whose name a post here is shown under
     * @param string $uploads where WordPress keeps files, below its directory ("wp-content/uploads")
     * @param list<string> $hosts the website's own, in small letters and without "www."
     * @param (Closure(string): string)|null $codes makes plain HTML of what the forum or a plugin wrote in ways of its own; null where nothing did. It does not see what stands in code.
     */
    public function __construct(
        private readonly Closure $member,
        private readonly Closure $post,
        private readonly Closure $author,
        private readonly string $uploads,
        private readonly array $hosts,
        private readonly ?Closure $codes,
        bool $smilies,
    ) {
        $this->writer = new MarkdownWriter(
            quotedPost: static fn (int $post): int => $post,
            attachment: static fn (array $attributes, string $words): ?int => (int) ($attributes['id'] ?? 0) ?: null,
            textSmilies: $smilies ? array_keys(self::SMILIES) : [],
            member: static fn (string $name, string $words): ?string => $name !== '' ? $name : null,
            ownSmilies: self::SMILIES,
        );
    }

    /**
     * @param array<string, int> $files a file as files() names it => attachment here
     */
    public function markdown(string $html, array $files = []): string
    {
        return trim($html) === '' ? '' : $this->writer->write($this->resolved($this->tree($html), $files));
    }

    /** The words alone: on one line, or with the lines they have. */
    public function plain(string $html, bool $lines = false): string
    {
        $text = $this->tree($html)->text();
        return trim(preg_replace($lines ? ['/[ \t]+/', '/ ?\n ?/', '/\n{3,}/'] : ['/\s+/u'], $lines ? [' ', "\n", "\n\n"] : [' '], $text) ?? '');
    }

    /**
     * The website's own images, and other files, that a text shows, by their paths below its uploads.
     *
     * @return list<string>
     */
    public function files(string $html): array
    {
        $html = $this->codes !== null ? CodesInHtml::outsideCode($html, $this->codes) : $html;
        if (!str_contains($html, $this->uploads)) {
            return [];
        }
        $found = [];
        preg_match_all('~<img\b[^>]*?\bsrc\s*=\s*(["\'])(.+?)\1|\[img\b[^\]]*\]\s*(\S+?)\s*\[/img\]~i', $html, $images, PREG_SET_ORDER);
        foreach ($images as $image) {
            $file = $this->file(html_entity_decode(($image[2] ?? '') ?: ($image[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($file !== null) {
                $found[$file] = true;
            }
        }
        return array_map(strval(...), array_keys($found));
    }

    /** The path below the website's uploads of a file with this address, null for any other. */
    public function file(string $address): ?string
    {
        if (preg_match('~^(?:(?:https?:)?//(?:www\.)?([^/:]+)(?::\d+)?)?/(?:[^?#]*?/)?' . preg_quote($this->uploads, '~') . '/([^?#]+)~i', trim($address), $m) !== 1) {
            return null;
        }
        return $m[1] === '' || in_array(strtolower($m[1]), $this->hosts, true) ? rawurldecode($m[2]) : null;
    }

    private function tree(string $html): MarkupNode
    {
        $html = str_replace(["\r\n", "\r"], "\n", $html);
        if (str_contains($html, '[')) {
            // What WordPress's own editor writes around an image, and before an address to embed.
            $html = preg_replace(['~\[caption\b[^\]]*\](.*?)\[/caption\]~is', '~\[embed\b[^\]]*\]\s*(\S+?)\s*\[/embed\]~i'], ['$1', "\n\n$1\n\n"], $html) ?? $html;
        }
        $html = $this->codes !== null ? CodesInHtml::outsideCode($html, $this->codes) : $html;
        return new HtmlParser(breaks: true)->parse(self::withAuthors($html));
    }

    /**
     * A quote that begins with a line saying whose it is, "Jane wrote:" with
     * a link to her post, has that as attributes, as HtmlParser reads them.
     */
    private static function withAuthors(string $html): string
    {
        if (!str_contains($html, '<blockquote')) {
            return $html;
        }
        $line = '<(div|p|span|em|cite)\b[^>]*\bclass=(["\'])[^"\']*quote[-_]?(?:title|author|cite)[^"\']*\2[^>]*>(.{0,500}?)</\1>';
        return preg_replace_callback("~<blockquote\\b[^>]*>\\s*(?:{$line}|(<a\\b[^>]*#post-\\d+[^>]*>[^<]*:\\s*</a>))~is", static function (array $m): string {
            $said = $m[4] ?? $m[3];
            $words = trim(html_entity_decode(strip_tags($said), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            // "Jane wrote:", in whatever language.
            $author = trim(preg_replace('/(?:\s+\p{L}+)?\s*:\W*$/u', '', $words) ?? $words);
            $from = preg_match('~(?:#post-|/reply/)(\d{1,18})~', $said, $post) === 1 ? $post[1] : '';
            return '<blockquote rel="' . htmlspecialchars($author, ENT_QUOTES) . '" data-from="' . $from . '">';
        }, $html) ?? $html;
    }

    /**
     * The tree with what the import knows: files as attachments, members and quoted posts as they are here.
     *
     * @param array<string, int> $files
     */
    private function resolved(MarkupNode $node, array $files, bool $mentions = true): MarkupNode
    {
        $attributes = $node->attributes;
        if ($node->tag === 'quote') {
            $from = $node->attribute('from');
            $post = preg_match('/^\d{1,18}$/', $from) === 1 ? ($this->post)((int) $from) : null;
            $author = $node->attribute('author');
            $attributes = ['author' => $author === '' && $post !== null ? ($this->author)($post) : $author] + ($post !== null ? ['post_id' => (string) $post] : []);
        }
        $copy = new MarkupNode($node->tag, $attributes, $node->source);
        // Neither the words of a link nor code name anybody.
        $mentions = $mentions && !in_array($node->tag, ['url', 'code', 'icode'], true);
        foreach ($node->children as $child) {
            if ($child instanceof MarkupNode) {
                $copy->append($this->element($child, $files, $mentions));
            } elseif ($mentions) {
                $this->words($child, $copy);
            } else {
                $copy->append($child);
            }
        }
        return $copy;
    }

    /**
     * @param array<string, int> $files
     */
    private function element(MarkupNode $node, array $files, bool $mentions): MarkupNode
    {
        $image = $node->tag === 'img' ? $node : ($node->tag === 'url' && count($node->children) === 1 && $node->children[0] instanceof MarkupNode && $node->children[0]->tag === 'img' ? $node->children[0] : null);
        $file = $image !== null ? $this->file($image->attribute('src')) : null;
        // An image that leads to its larger self is one image.
        if ($file !== null && isset($files[$file]) && ($image === $node || $this->file($node->attribute('url')) !== null)) {
            return new MarkupNode('attachment', ['id' => (string) $files[$file]]);
        }
        // A file the import could not bring along, and which is no image.
        if ($image === $node && preg_match('~\.(?:pdf|docx?|xlsx?|pptx?|od[tsp]|rtf|txt|csv|zip|rar|7z|gz|tar|mp3|ogg|wav|mp4|webm|mov|xml|html?)(?:[?#]|$)~i', $node->attribute('src')) === 1) {
            $link = new MarkupNode('url', ['url' => $node->attribute('src')]);
            $link->append($node->attribute('alt') !== '' ? $node->attribute('alt') : $node->attribute('src'));
            return $link;
        }
        // BuddyPress made a link of who was mentioned.
        if ($mentions && $node->tag === 'url' && preg_match('/^@([0-9a-z][0-9a-z_-]{0,59})$/i', trim($node->text()), $m) === 1 && ($name = $this->name($m[1])) !== null) {
            return new MarkupNode('member', ['default' => $name]);
        }
        return $this->resolved($node, $files, $mentions);
    }

    /** Words, with the members they mention as they are called here. */
    private function words(string $text, MarkupNode $to): void
    {
        $at = 0;
        preg_match_all(self::MENTION, $text, $mentions, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($mentions as [[, $position], [$written]]) {
            // "@jane-" and "@jane_": what follows the name.
            foreach (array_unique([$written, rtrim($written, '-_')]) as $as) {
                $name = $this->name($as);
                if ($name !== null) {
                    $to->append(substr($text, $at, $position - $at));
                    $to->append(new MarkupNode('member', ['default' => $name]));
                    $at = $position + 1 + strlen($as);
                    break;
                }
            }
        }
        $to->append(substr($text, $at));
    }

    private function name(string $written): ?string
    {
        $key = strtolower($written);
        if (!array_key_exists($key, $this->names)) {
            // Enough for a batch of posts, and no more than fits in memory for a large forum.
            $this->names = count($this->names) < 5000 ? $this->names : [];
            $this->names[$key] = ($this->member)($key);
        }
        return $this->names[$key];
    }
}
