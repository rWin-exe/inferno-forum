<?php

declare(strict_types=1);

namespace Inferno\Import\Vanilla;

use Closure;
use Inferno\Import\Markup\BbCodeParser;
use Inferno\Import\Markup\HtmlParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\MarkupNode;

/**
 * Text of Vanilla's as the board's Markdown. Vanilla keeps with each text the
 * format it was written in (HTML, Markdown, BBCode, plain text, or what one
 * of its editors stored), and one forum often holds several of them.
 */
final class VanillaMarkup
{
    /** Members named in a text; a name with spaces stands in quotation marks. */
    private const string MENTION = '/(?<=^|[\s(\[{<>"\'*_~!?,;:])@(?:"([^"\n]{1,60})"|([\p{L}\p{N}_][\p{L}\p{M}\p{N}_.\-]{0,59}))/u';
    /** Posts quoted within quoted posts beyond this are left out. */
    private const int QUOTES = 4;

    private readonly VanillaMarkdown $markdown;
    /** @var array<string, string|null> members looked up by name: in small letters => their name here */
    private array $names = [];

    /**
     * @param Closure(string): ?string $named a member's name in Vanilla, in small letters => their name here
     * @param Closure(int): ?string $member a member's number in Vanilla => their name here
     * @param Closure(string, int): ?int $post "discussion" or "comment" and its number => the post here
     */
    public function __construct(private readonly Closure $named, private readonly Closure $member, private readonly Closure $post)
    {
        $this->markdown = new VanillaMarkdown(
            $this->name(...),
            $this->postOf(...),
            fn (string $html, array $files): string => $this->markdown($html, 'html', $files),
            fn (string $html): array => $this->files($html, 'html'),
        );
    }

    /**
     * The files a text shows or links to, as file() names them.
     *
     * @return list<string>
     */
    public function files(string $text, string $format): array
    {
        if (!str_contains($text, 'uploads') && !str_contains($text, 'mediaID') && !str_contains($text, '/download/')) {
            return [];
        }
        if (self::format($format) === 'markdown') {
            return $this->markdown->files($text);
        }
        $found = [];
        self::filesOf($this->tree($text, $format), $found);
        return array_keys($found);
    }

    /**
     * @param array<string, int> $files a file as files() names it => attachment here
     */
    public function markdown(string $text, string $format, array $files = []): string
    {
        $format = self::format($format);
        if ($format === 'markdown') {
            return $this->markdown->convert($text, $files);
        }
        $rich = $format === 'rich' || $format === 'rich2';
        return new MarkdownWriter(
            quotedPost: static fn (int $post): int => $post,
            attachment: static fn (array $attributes, string $words): ?int => (int) ($attributes['id'] ?? 0) ?: null,
            // Vanilla's editors store an emoji as the character; what looks like a smiley there is text.
            textSmilies: $rich ? [] : MarkdownWriter::TEXT_SMILIES,
            member: static fn (string $name, string $words): ?string => $name !== '' ? $name : null,
        )->write($this->resolved($this->tree($text, $format), $files, !$rich));
    }

    /** A text without any formatting: on one line, or with the lines it has. */
    public function plain(string $text, string $format, bool $lines = false): string
    {
        $text = $this->tree($text, $format)->text();
        return trim(preg_replace($lines ? ['/[ \t]+/', '/ ?\n ?/', '/\n{3,}/'] : ['/\s+/u'], $lines ? [' ', "\n", "\n\n"] : [' '], $text) ?? '');
    }

    /** A file by its address, if it is one of the forum's: "path:…" below its uploads/, or "media:…" for the number the first upload plugin linked to. */
    public static function file(string $address): ?string
    {
        return match (true) {
            preg_match('~(?:^|/)uploads/([^\s?#"\'<>]+)~', $address, $m) === 1 => 'path:' . rawurldecode($m[1]),
            preg_match('~/discussion/download/([1-9]\d{0,17})(?:/|$)~', $address, $m) === 1 => 'media:' . $m[1],
            default => null,
        };
    }

    /**
     * Whose words a quote in BBCode holds and where from, by what stands
     * behind its "=": "Jane", "Jane;c-12" and "Jane;12" (a comment), or
     * "Jane;d-3" (a discussion).
     *
     * @return array{string, string} the name, and "comment:12" or ""
     */
    public static function origin(string $value): array
    {
        return preg_match('/^(.*?);\s*(?:([cd])-)?([1-9]\d{0,17})\s*$/s', $value, $m) === 1
            ? [trim($m[1]), ($m[2] === 'd' ? 'discussion:' : 'comment:') . $m[3]]
            : [trim($value), ''];
    }

    /**
     * A text with the members it mentions replaced.
     *
     * @param Closure(string): ?string $replace a name as written => what stands for the mention, null to leave it
     */
    public static function withMentions(string $text, Closure $replace): string
    {
        if (!str_contains($text, '@')) {
            return $text;
        }
        return preg_replace_callback(self::MENTION, static function (array $m) use ($replace): string {
            if ($m[1] !== '') {
                return $replace($m[1]) ?? $m[0];
            }
            // Vanilla's names have no dots or hyphens unless the forum allowed them: "@jane." and "@jane-ish" name jane.
            $written = $m[2];
            foreach ([$written, rtrim($written, '._-'), (string) strtok($written, '.-')] as $name) {
                $here = $name !== '' ? $replace($name) : null;
                if ($here !== null) {
                    return $here . substr($written, strlen($name));
                }
            }
            return $m[0];
        }, $text) ?? $text;
    }

    private static function format(string $format): string
    {
        $format = strtolower(trim($format));
        // Texts from before Vanilla kept the format are HTML, its first one.
        return $format === '' || $format === 'raw' || $format === 'display' ? 'html' : $format;
    }

    private function tree(string $text, string $format, int $depth = 0): MarkupNode
    {
        $format = self::format($format);
        $rich = $format === 'rich' || $format === 'rich2'
            ? new VanillaRich(fn (string $quoted, string $as): MarkupNode => $depth < self::QUOTES ? $this->tree($quoted, $as, $depth + 1) : new MarkupNode())->parse($text)
            : null;
        if ($rich !== null) {
            return $rich;
        }
        switch ($format) {
            case 'html':
                return new HtmlParser(breaks: true)->parse(self::tagsAsHtml($text));
            case 'wysiwyg':
                return new HtmlParser(breaks: false)->parse(self::tagsAsHtml($text));
            case 'bbcode':
                return new BbCodeParser()->parse(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            default:
                $root = new MarkupNode();
                $root->append(BbCodeParser::fromStoredHtml(str_replace(["\r\n", "\r"], "\n", $text)));
                return $root;
        }
    }

    /** Vanilla read quotes and spoilers in BBCode in every format. */
    private static function tagsAsHtml(string $html): string
    {
        if (!str_contains($html, '[')) {
            return $html;
        }
        $html = preg_replace_callback('~\[quote(?:\s+author)?(?:=(?:"|&quot;)?([^\]\n]*?)(?:"|&quot;)?)?\]~i', static function (array $m): string {
            [$author, $origin] = self::origin(html_entity_decode($m[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return '<blockquote rel="' . htmlspecialchars($author, ENT_QUOTES) . '" data-from="' . $origin . '">';
        }, $html) ?? $html;
        return str_ireplace(['[/quote]', '[spoiler]', '[/spoiler]'], ['</blockquote>', '<div class="Spoiler">', '</div>'], $html);
    }

    /**
     * @param array<string, true> $found
     */
    private static function filesOf(MarkupNode $node, array &$found): void
    {
        foreach ($node->children as $child) {
            if ($child instanceof MarkupNode) {
                foreach (self::filesIn($child) as $file) {
                    $found[$file] = true;
                }
                self::filesOf($child, $found);
            }
        }
    }

    /**
     * What an image, link or file element may be of, the number first.
     *
     * @return list<string>
     */
    private static function filesIn(MarkupNode $node): array
    {
        if (!in_array($node->tag, ['img', 'url', 'file'], true)) {
            return [];
        }
        $media = (int) $node->attribute('media');
        $address = self::file($node->attribute('src', 'url', 'default') ?: ($node->tag === 'img' ? trim($node->text()) : ''));
        return array_values(array_filter([$media > 0 ? 'media:' . $media : null, $address], is_string(...)));
    }

    /**
     * The tree with what the import knows: files as attachments, members and quoted posts as they are here.
     *
     * @param array<string, int> $files
     */
    private function resolved(MarkupNode $node, array $files, bool $mentions): MarkupNode
    {
        $attributes = $node->attributes;
        if ($node->tag === 'quote') {
            // "from" says what is quoted; BBCode writes that behind the name.
            [$author, $origin] = self::origin($node->attribute('author', 'default', 'name'));
            $post = $this->postOf($node->attribute('from') ?: $origin);
            $attributes = ['author' => $this->name($author) ?? $author] + ($post !== null ? ['post_id' => (string) $post] : []);
        }
        $copy = new MarkupNode($node->tag, $attributes, $node->source);
        // Neither the words of a link nor code name anybody.
        $mentions = $mentions && !in_array($node->tag, ['url', 'code', 'icode', 'pre', 'php'], true);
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
        foreach (self::filesIn($node) as $file) {
            if (isset($files[$file])) {
                return new MarkupNode('attachment', ['id' => (string) $files[$file]]);
            }
        }
        if ($node->tag === 'mention') {
            $written = $node->attribute('name');
            $name = ($this->member)((int) $node->attribute('member')) ?? $this->name($written);
            $mention = new MarkupNode('member', ['default' => $name ?? '']);
            $mention->append('@' . $written);
            return $mention;
        }
        if ($node->tag === 'file') {
            // A file that did not come over: a link to where it was, or its name.
            $link = new MarkupNode('url', ['url' => $node->attribute('url')]);
            $link->append($node->attribute('name', 'url'));
            return $link;
        }
        return $this->resolved($node, $files, $mentions);
    }

    /** Words, with the members they mention as they are called here. */
    private function words(string $text, MarkupNode $to): void
    {
        /** @var list<string> $mentioned */
        $mentioned = [];
        $marked = self::withMentions($text, function (string $written) use (&$mentioned): ?string {
            $name = $this->name($written);
            if ($name === null) {
                return null;
            }
            $mentioned[] = $name;
            return "\x04" . (count($mentioned) - 1) . "\x04";
        });
        foreach (explode("\x04", $marked) as $index => $part) {
            if ($index % 2 === 1 && isset($mentioned[(int) $part])) {
                $to->append(new MarkupNode('member', ['default' => $mentioned[(int) $part]]));
            } else {
                $to->append($part);
            }
        }
    }

    /** A member's name here, by their name in Vanilla. */
    private function name(string $written): ?string
    {
        $key = mb_strtolower(trim($written));
        if ($key === '') {
            return null;
        }
        if (!array_key_exists($key, $this->names)) {
            // Enough for a batch of posts, and no more than fits in memory for a large forum.
            $this->names = count($this->names) < 5000 ? $this->names : [];
            $this->names[$key] = ($this->named)($key);
        }
        return $this->names[$key];
    }

    /** The post here that "comment:12" or "discussion:3" is. */
    private function postOf(string $origin): ?int
    {
        return preg_match('/^(comment|discussion):(\d{1,18})$/', $origin, $m) === 1 ? ($this->post)($m[1], (int) $m[2]) : null;
    }
}
