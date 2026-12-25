<?php

declare(strict_types=1);

namespace Inferno\Import\Woltlab;

use Closure;
use Dom\Element;
use Dom\HTMLDocument;
use Inferno\Import\Markup\BbCodeParser;
use Inferno\Import\Markup\CodesInHtml;
use Inferno\Import\Markup\HtmlParser;
use Inferno\Import\Markup\MarkdownWriter;
use Inferno\Import\Markup\MarkupNode;
use Inferno\Support\Value;

/**
 * WoltLab's texts as the board's Markdown. Since WoltLab Suite they are HTML
 * with elements of its own for quotes, spoilers and the codes it still has;
 * before, they were BBCode, whose values stand one after the other
 * ("[attach=12,left]", "[quote='Mira','…&postID=34#post34']").
 */
final readonly class WoltlabMarkup
{
    /** What an image's address becomes while the text is read: a file, by its number here, and a smiley. */
    private const string FILE = 'attachment:';
    private const string SMILEY = 'emoticon:';

    /** Codes that play something from elsewhere, and others beyond those everybody has. */
    private const array PLAYERS = ['media', 'youtube', 'video', 'myvideo', 'myspace', 'googlevideo', 'clipfish', 'sevenload'];
    private const array TAGS = [...self::PLAYERS, 'user', 'group'];

    /** Code by its language: "[java]", "[mysql=3]" with the number of its first line. */
    private const string LANGUAGES = 'php|java|css|html|xml|tpl|js|c|mysql|nfo';

    /** How version 2 began a quote. */
    private const string SAID = '~\[quote\]\s*(?:\[url=([^\]\n]*)\])?\s*\[i\]\s*(?:\[url=([^\]\n]*)\])?\s*(?:Original von|Originally posted by)\s+([^\[\n]{1,60}?)\s*(?:\[/url\])?\s*\[/i\]\s*(?:\[/url\])?~i';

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
     * @param array<int, int> $files the files of the post or message, by their numbers there => here
     */
    public function markdown(WoltlabText $text, array $files = []): string
    {
        return trim($text->text) === '' ? '' : new MarkdownWriter(
            quotedPost: $this->post,
            attachment: static fn (array $attributes, string $words): ?int => (int) ($attributes['id'] ?? 0) ?: null,
            textSmilies: $text->hasSmilies ? array_keys($this->smilies) : [],
            member: fn (string $id, string $name): ?string => ctype_digit($id) ? ($this->member)((int) $id) : null,
            ownSmilies: $this->smilies,
        )->write($this->resolved($this->tree($text, $files), $files));
    }

    /** A post with what stood above it. */
    public static function titled(string $title, string $markdown): string
    {
        if ($title === '') {
            return $markdown;
        }
        [$root, $words] = [new MarkupNode(), new MarkupNode('b')];
        $words->append($title);
        $root->append($words);
        return trim(new MarkdownWriter()->write($root) . "\n\n{$markdown}");
    }

    /** The words alone, in their lines. */
    public function plain(WoltlabText $text): string
    {
        return trim(preg_replace(['/[ \t]+/', '/ ?\n ?/', '/\n{3,}/'], [' ', "\n", "\n\n"], $this->tree($text, [])->text()) ?? '');
    }

    /**
     * @param array<int, int> $files
     */
    private function tree(WoltlabText $text, array $files): MarkupNode
    {
        if (!$text->isHtml) {
            $root = new MarkupNode();
            $root->append($text->text);
            return $text->hasCodes ? new BbCodeParser([...self::TAGS, ...$this->codes])->parse(self::usual($text->text)) : $root;
        }
        $html = $text->text;
        if ($text->hasCodes) {
            $html = preg_replace_callback(
                '~\[(code|' . self::LANGUAGES . ')\b([^\]\n]*)\](.*?)\[/\1\]~is',
                static fn (array $m): string => '<pre class="lang-' . self::language($m[1], self::values($m[2])) . '">' . htmlspecialchars(trim($m[3], "\r\n"), ENT_QUOTES) . '</pre>',
                $html,
            ) ?? $html;
            $html = CodesInHtml::outsideCode($html, fn (string $part): string => $this->codesAsHtml($part, $files));
        }
        return new HtmlParser(
            // Who wrote HTML without any for lines had lines in the text.
            breaks: $text->hasCodes && preg_match('~<(?:br|p|div|table|ul|ol)\b~i', $text->text) !== 1,
            prepare: fn (HTMLDocument $document) => $this->prepare($document, $files),
        )->parse($html);
    }

    /** Codes only its forums had, as those everybody has. */
    private static function usual(string $text): string
    {
        $text = preg_replace_callback('~\[(' . self::LANGUAGES . ')(?:=[^\]\n]*)?\](.*?)\[/\1\]~is', static fn (array $m): string => '[code=' . self::language($m[1], []) . "]{$m[2]}[/code]", $text) ?? $text;
        return preg_replace_callback(self::SAID, static fn (array $m): string => "[quote='" . addcslashes($m[3], "'\\") . "','" . addcslashes($m[1] ?: $m[2], "'\\") . "']", $text) ?? $text;
    }

    /**
     * The language of code: the name of its own code, or the first value that is neither the number of a line nor the name of a file.
     *
     * @param list<string> $values
     */
    private static function language(string $code, array $values): string
    {
        $code = strtolower($code);
        return match ($code) {
            'code' => strtolower((string) preg_replace('/[^\w+#-]/', '', array_find($values, static fn (string $value): bool => $value !== '' && !ctype_digit($value) && !str_contains($value, '.')) ?? '')),
            'mysql' => 'sql',
            'tpl' => 'smarty',
            'nfo' => '',
            default => $code,
        };
    }

    /**
     * The values of a code: "='Mira',12,left" or, where a tag was read, all of it.
     *
     * @return list<string>
     */
    private static function values(string $written): array
    {
        if (preg_match('/^(?:\[[a-z0-9*]+)?=(.*?)\]?$/is', trim($written), $m) !== 1) {
            return [];
        }
        preg_match_all('~(?:^|,)\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"([^"]*)"|([^,]*))~s', $m[1], $values, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        return array_map(static fn (array $one): string => trim($one[1] !== null ? (preg_replace('~\\\\(.)~s', '$1', $one[1]) ?? '') : $one[2] ?? $one[3] ?? ''), $values);
    }

    /**
     * BBCode among HTML that somebody wrote themselves, before WoltLab Suite.
     *
     * @param array<int, int> $files
     */
    private function codesAsHtml(string $html, array $files): string
    {
        $html = preg_replace_callback('~\[attach\b([^\]\n]*)\](?:\s*(\d{1,18})\s*)?(?:\[/attach\])?~i', static function (array $m) use ($files): string {
            $file = $files[(int) (self::values($m[1])[0] ?? $m[2] ?? 0)] ?? null;
            return $file === null ? '' : '<img src="' . self::FILE . $file . '">';
        }, $html) ?? $html;
        $html = preg_replace_callback('~\[(' . implode('|', self::PLAYERS) . ')\b([^\]\n]*)\]\s*([^\[\s]*)\s*\[/\1\]~i', static fn (array $m): string => '<iframe src="' . htmlspecialchars((self::values($m[2])[0] ?? '') ?: $m[3], ENT_QUOTES, double_encode: false) . '"></iframe>', $html) ?? $html;
        $html = preg_replace_callback('~\[quote(=[^\]\n]*)\]~i', fn (array $m): string => '<blockquote rel="' . htmlspecialchars(self::values($m[1])[0] ?? '', ENT_QUOTES, double_encode: false) . '" data-from="' . $this->postAt(self::values($m[1])[1] ?? '') . '">', $html) ?? $html;
        return CodesInHtml::asHtml($html);
    }

    /**
     * Says in words HtmlParser knows what WoltLab Suite says in elements of its own.
     *
     * @param array<int, int> $files
     */
    private function prepare(HTMLDocument $document, array $files): void
    {
        foreach ($document->querySelectorAll('woltlab-metacode-marker, img.woltlabSuiteMedia') as $mark) {
            $mark->remove();
        }
        foreach ($document->querySelectorAll('woltlab-metacode') as $code) {
            $new = $this->code($code, $files, $document);
            // What it has no other word for leaves its text.
            $new === null ? $code->replaceWith(...iterator_to_array($code->childNodes)) : $code->replaceWith($new);
        }
        foreach ($document->querySelectorAll('woltlab-quote') as $quote) {
            $quote->replaceWith(self::element($document, 'blockquote', [
                'rel' => trim((string) $quote->getAttribute('data-author')), 'data-from' => (string) $this->postAt((string) $quote->getAttribute('data-link')),
            ], $quote));
        }
        foreach ($document->querySelectorAll('woltlab-spoiler') as $spoiler) {
            $details = self::element($document, 'details', [], $spoiler);
            $details->prepend(self::element($document, 'summary', [], (string) $spoiler->getAttribute('data-label')));
            $spoiler->replaceWith($details);
        }
        foreach ($document->querySelectorAll('pre') as $code) {
            if (str_contains((string) $code->getAttribute('class'), 'woltlabHtml')) {
                // HTML that was shown as what it is, not as its source.
                $shown = self::element($document, 'div', []);
                $shown->innerHTML = (string) $code->textContent;
                $code->replaceWith($shown);
                continue;
            }
            $language = trim((string) $code->getAttribute('data-highlighter'));
            if ($language !== '') {
                $code->setAttribute('class', "lang-{$language}");
            }
            $name = trim((string) $code->getAttribute('data-file'));
            if ($name !== '') {
                $code->before(self::element($document, 'p', [], $name));
            }
        }
        foreach ($document->querySelectorAll('img') as $image) {
            $class = (string) $image->getAttribute('class');
            $file = (int) $image->getAttribute('data-attachment-id');
            if (str_contains($class, 'smiley')) {
                $image->setAttribute('class', '');
                $image->setAttribute('src', self::SMILEY);
            } elseif ($file > 0) {
                isset($files[$file]) ? $image->setAttribute('src', self::FILE . $files[$file]) : $image->remove();
            }
        }
    }

    /**
     * What one of the codes WoltLab Suite still has is in HTML.
     *
     * @param array<int, int> $files
     */
    private function code(Element $code, array $files, HTMLDocument $document): Element|string|null
    {
        $values = Value::array(json_decode((string) base64_decode((string) $code->getAttribute('data-attributes'), true), true));
        $first = Value::string($values[0] ?? '');
        $text = trim((string) $code->textContent);
        $own = $first !== '' ? $first : $text;
        $file = $files[(int) $first] ?? null;
        return match (strtolower((string) $code->getAttribute('data-name'))) {
            'user' => self::element($document, 'a', ['class' => 'mention', 'data-userid' => $first, 'data-username' => $text]),
            'group' => self::element($document, 'a', ['class' => 'mention', 'data-username' => $text]),
            'attach' => $file === null ? '' : self::element($document, 'img', ['src' => self::FILE . $file]),
            'media' => self::element($document, 'iframe', ['src' => $own]),
            'email' => self::element($document, 'a', ['href' => "mailto:{$own}"], $text !== '' ? $text : $own),
            'url' => self::element($document, 'a', ['href' => $own], $text !== '' ? $code : $own),
            's' => self::element($document, 's', [], $code),
            // An article, and a picture that belonged to no post.
            'wsa', 'wsm' => '',
            // A page, by its title.
            'wsp' => Value::string($values[1] ?? ''),
            default => null,
        };
    }

    /**
     * @param array<string, string> $attributes
     * @param Element|string $holding its text, or the element whose contents it takes over
     */
    private static function element(HTMLDocument $document, string $tag, array $attributes, Element|string $holding = ''): Element
    {
        $element = $document->createElement($tag);
        foreach ($attributes as $name => $value) {
            $element->setAttribute($name, $value);
        }
        $element->append(...is_string($holding) ? [$holding] : iterator_to_array($holding->childNodes));
        return $element;
    }

    /** The post an address leads to, if it is one of this forum; 0 for none. */
    private function postAt(string $address): int
    {
        $host = static fn (string $of): string => strtolower((string) preg_replace('/^www\./i', '', (string) parse_url($of, PHP_URL_HOST)));
        $isElsewhere = $this->address !== '' && $host($address) !== '' && $host($address) !== $host($this->address);
        return !$isElsewhere && preg_match('~(?:[?&;]postID=|#post)(\d{1,18})~i', $address, $m) === 1 ? (int) $m[1] : 0;
    }

    /**
     * @param array<int, int> $files
     */
    private function resolved(MarkupNode $node, array $files): MarkupNode
    {
        $values = self::values($node->source);
        $first = $values[0] ?? '';
        // Those that say all in themselves.
        $whole = match (true) {
            $node->tag === 'img' => $this->image($node, $first),
            $node->tag === 'attach' => self::file($files[(int) ($first !== '' ? $first : trim($node->text()))] ?? null),
            $node->tag === 'mention' => self::holding('member', ['default' => $node->attribute('member')], '@' . $node->attribute('name')),
            // Groups have other names here, so nobody is meant.
            $node->tag === 'user', $node->tag === 'group' => self::holding('member', ['default' => $node->tag === 'user' ? $first : ''], '@' . trim($node->text())),
            $node->source !== '' && in_array($node->tag, self::PLAYERS, true) => new MarkupNode('media', ['url' => $first !== '' ? $first : trim($node->text())], $node->source),
            default => null,
        };
        if ($whole !== null) {
            return $whole;
        }
        $copy = match ($node->tag) {
            'quote' => new MarkupNode('quote', [
                'author' => $node->source !== '' ? $first : $node->attribute('author'),
                'post' => (string) ($node->source !== '' ? $this->postAt($values[1] ?? '') : (int) $node->attribute('from')),
            ], $node->source),
            'code' => new MarkupNode('code', ['lang' => $node->source !== '' ? self::language('code', $values) : $node->attribute('lang')], $node->source),
            'spoiler' => new MarkupNode('spoiler', ['title' => $node->source !== '' ? $first : $node->attribute('title')], $node->source),
            'url' => new MarkupNode('url', ['url' => $this->absolute($node->attribute('url', 'default') ?: trim($node->text()))], $node->source),
            default => new MarkupNode($node->tag, $node->attributes, $node->source),
        };
        foreach ($node->children as $child) {
            $copy->append(is_string($child) ? $child : $this->resolved($child, $files));
        }
        return $copy;
    }

    private function image(MarkupNode $node, string $first): MarkupNode
    {
        $source = $node->attribute('src') ?: ($first !== '' ? $first : trim($node->text()));
        return match (true) {
            str_starts_with($source, self::FILE) => self::file((int) substr($source, strlen(self::FILE))),
            $source === self::SMILEY => self::holding('emoticon', [], $node->attribute('alt')),
            default => new MarkupNode('img', ['src' => $this->absolute($source), 'alt' => $node->attribute('alt')], $node->source),
        };
    }

    /** An address of the forum's own as it is from elsewhere. */
    private function absolute(string $address): string
    {
        return $this->address !== '' && preg_match('~^(?:\./)?(?:index|thread|board|profile|attachment)\.php\b~i', $address) === 1 ? "{$this->address}/" . (preg_replace('~^\./~', '', $address) ?? $address) : $address;
    }

    /** A file here; of one that is gone, its number would say nothing. */
    private static function file(?int $file): MarkupNode
    {
        return $file === null ? new MarkupNode() : new MarkupNode('attachment', ['id' => (string) $file]);
    }

    /**
     * @param array<string, string> $attributes
     */
    private static function holding(string $tag, array $attributes, string $text): MarkupNode
    {
        $node = new MarkupNode($tag, $attributes);
        $node->append($text);
        return $node;
    }
}
