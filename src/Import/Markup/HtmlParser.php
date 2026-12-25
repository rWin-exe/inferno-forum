<?php

declare(strict_types=1);

namespace Inferno\Import\Markup;

use Closure;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;

/**
 * HTML as a tree: what people wrote as HTML themselves (where a line break
 * in the text may show as one), and what an editor wrote for them (where it
 * is a space). Quotes and spoilers are recognised by the classes Vanilla
 * gave them.
 *
 * Looks Markdown has no words for (colours, sizes, alignment) keep their
 * text; scripts, styles and forms are left out.
 */
final class HtmlParser
{
    /** Elements that hold paragraphs of their own. */
    private const array PARAGRAPHS = ['p', 'dl', 'section', 'article', 'aside', 'header', 'footer', 'main', 'figure', 'address', 'hgroup'];
    /** Elements on lines of their own. */
    private const array LINES = ['div', 'center', 'dt', 'dd', 'figcaption', 'caption', 'legend', 'nav', 'fieldset', 'tr'];
    private const array LEFT_OUT = [
        'script', 'style', 'template', 'noscript', 'head', 'title', 'meta', 'link', 'base', 'param', 'track', 'input', 'button',
        'select', 'textarea', 'svg', 'math', 'canvas', 'col', 'colgroup',
    ];
    private const array SAME = [
        'b' => 'b', 'strong' => 'b', 'i' => 'i', 'em' => 'i', 'cite' => 'i', 'dfn' => 'i', 's' => 's', 'strike' => 's', 'del' => 's',
        'h1' => 'h2', 'h2' => 'h2', 'h3' => 'h3', 'h4' => 'h4', 'h5' => 'h5', 'h6' => 'h6',
    ];
    /** Elements inside elements beyond this keep only their text. */
    private const int DEPTH = 100;

    /** What the text ends with so far: "" at the start and after a block, "break" after <br>, else its last character's kind. */
    private string $end = '';

    /**
     * @param bool $breaks whether a line break in the text shows as one
     * @param (Closure(HTMLDocument): void)|null $prepare puts what a forum's editor writes in ways of its own into words read here
     */
    public function __construct(private readonly bool $breaks, private readonly ?Closure $prepare = null)
    {
    }

    public function parse(string $html): MarkupNode
    {
        $this->end = '';
        $root = new MarkupNode();
        $document = HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR, 'UTF-8');
        if ($this->prepare !== null) {
            ($this->prepare)($document);
        }
        if ($document->body !== null) {
            $this->children($document->body, $root, 0);
        }
        return $root;
    }

    private function children(Node $from, MarkupNode $to, int $depth, ?Element $without = null): void
    {
        foreach ($from->childNodes as $child) {
            if ($child instanceof Text) {
                $this->text($child->data, $to);
            } elseif ($child instanceof Element && $child !== $without) {
                $depth < self::DEPTH ? $this->element($child, $to, $depth + 1) : $this->text((string) $child->textContent, $to);
            }
        }
    }

    private function text(string $text, MarkupNode $to): void
    {
        // Editors write spaces that do not break, and characters without a width, where people see nothing of them.
        $text = str_replace(["\u{A0}", "\u{200B}", "\u{FEFF}", "\r\n", "\r"], [' ', '', '', "\n", "\n"], $text);
        $text = $this->breaks
            ? (preg_replace(['/[ \t\f]+/', '/ ?\n ?/'], [' ', "\n"], $text) ?? $text)
            : (preg_replace('/[ \t\n\f]+/', ' ', $text) ?? $text);
        $text = match ($this->end) {
            '' => ltrim($text, " \n"),
            // The line break written after a <br> is the same one.
            'break' => ltrim(preg_replace('/^ ?\n/', '', $text) ?? $text, ' '),
            'space' => ltrim($text, ' '),
            default => $text,
        };
        if ($text !== '') {
            $to->append($text);
            $this->end = str_ends_with($text, ' ') || str_ends_with($text, "\n") ? 'space' : 'text';
        }
    }

    private function element(Element $element, MarkupNode $to, int $depth): void
    {
        $tag = strtolower($element->localName);
        $class = ' ' . strtolower((string) $element->getAttribute('class')) . ' ';
        if (in_array($tag, self::LEFT_OUT, true) || str_contains($class, ' spoilerreveal ')) {
            return;
        }
        if (isset(self::SAME[$tag])) {
            $node = new MarkupNode(self::SAME[$tag]);
            $heading = $tag[0] === 'h';
            $this->end = $heading ? '' : $this->end;
            $this->children($element, $node, $depth);
            $this->end = $heading ? '' : $this->end;
            $to->append($node);
            return;
        }
        match ($tag) {
            'br' => $this->lineBreak($to),
            'hr' => $this->block(new MarkupNode('hr'), $to),
            'a' => $this->link($element, $to, $depth),
            'img' => $this->image($element, $class, $to),
            'code', 'kbd', 'samp', 'tt' => $this->code($element, $class, $to),
            'pre' => $this->block($this->codeBlock($element, $class), $to),
            'blockquote' => str_contains($class, 'spoiler') ? $this->spoiler($element, $to, $depth) : $this->quote($element, $to, $depth),
            'details' => $this->spoiler($element, $to, $depth),
            'ul', 'ol', 'menu' => $this->block($this->listOf($element, $tag, $depth), $to),
            'table' => $this->table($element, $to, $depth),
            'iframe', 'embed', 'object', 'video', 'audio', 'source' => $this->media($element, $to, $depth),
            'q' => $this->quotation($element, $to, $depth),
            default => match (true) {
                preg_match('/ (?:user)?spoiler /', $class) === 1 => $this->spoiler($element, $to, $depth),
                in_array($tag, self::PARAGRAPHS, true) => $this->lines($element, $to, $depth, "\n\n"),
                in_array($tag, self::LINES, true) => $this->lines($element, $to, $depth, "\n"),
                default => $this->children($element, $to, $depth),
            },
        };
    }

    private function lineBreak(MarkupNode $to): void
    {
        $to->append("\n");
        $this->end = 'break';
    }

    /** A paragraph or line: apart from the text before and after it. */
    private function lines(Element $element, MarkupNode $to, int $depth, string $apart): void
    {
        $this->apart($to, $apart);
        $this->children($element, $to, $depth);
        $this->apart($to, $apart);
    }

    private function apart(MarkupNode $to, string $apart): void
    {
        // Two lines side by side ("</div><div>") are one line break apart.
        if ($apart === "\n\n" || $this->end !== '') {
            $to->append($apart);
        }
        $this->end = '';
    }

    private function block(MarkupNode $node, MarkupNode $to): void
    {
        $to->append($node);
        $this->end = '';
    }

    private function link(Element $element, MarkupNode $to, int $depth): void
    {
        $address = trim((string) $element->getAttribute('href'));
        $class = strtolower((string) $element->getAttribute('class'));
        $name = trim((string) $element->getAttribute('data-username'));
        if ($name !== '' && str_contains($class, 'mention')) {
            $node = new MarkupNode('mention', ['name' => $name, 'member' => trim((string) $element->getAttribute('data-userid'))]);
            $to->append($node);
            $this->end = 'text';
            return;
        }
        if ($address === '') {
            $this->children($element, $to, $depth);
            return;
        }
        $node = new MarkupNode('url', ['url' => $address]);
        $this->children($element, $node, $depth);
        $to->append($node);
    }

    private function image(Element $element, string $class, MarkupNode $to): void
    {
        $words = trim((string) $element->getAttribute('alt')) ?: trim((string) $element->getAttribute('title'));
        $source = trim((string) $element->getAttribute('src'));
        if (str_contains($class, ' emoji ') || str_contains($class, ' smiley ')) {
            $this->text($words, $to);
        } elseif ($source !== '' && !str_starts_with(strtolower($source), 'data:')) {
            $to->append(new MarkupNode('img', ['src' => $source, 'alt' => $words]));
            $this->end = 'text';
        }
    }

    private function code(Element $element, string $class, MarkupNode $to): void
    {
        $code = self::verbatim($element);
        if (str_contains($class, 'codeblock') || str_contains(trim($code, "\n"), "\n")) {
            $this->block($this->codeBlock($element, $class), $to);
            return;
        }
        $node = new MarkupNode('icode');
        $node->append($code);
        $to->append($node);
        $this->end = 'text';
    }

    /** <pre>, whose <code> may name the language it is in: class="lang-php", "language-php". */
    private function codeBlock(Element $element, string $class): MarkupNode
    {
        $inner = $element->querySelector('code');
        $classes = $class . ' ' . strtolower((string) $inner?->getAttribute('class'));
        $node = new MarkupNode('code', preg_match('/(?:^|\s)lang(?:uage)?-([\w+#-]{1,30})/', $classes, $m) === 1 ? ['lang' => $m[1]] : []);
        $node->append(self::verbatim($element));
        return $node;
    }

    /** The text of code as it is, with <br> as the line break it is. */
    private static function verbatim(Node $node): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= match (true) {
                $child instanceof Text => $child->data,
                $child instanceof Element && strtolower($child->localName) === 'br' => "\n",
                $child instanceof Element => $child->childNodes->length > 0 && $child->querySelector('br') !== null ? self::verbatim($child) : (string) $child->textContent,
                default => '',
            };
        }
        return str_replace("\u{A0}", ' ', $text);
    }

    /**
     * A quote. Vanilla names who wrote it in rel="Name", or in a line of its
     * own ("Name said:") that links to the member and, sometimes, to the
     * comment.
     */
    private function quote(Element $element, MarkupNode $to, int $depth): void
    {
        $author = trim((string) $element->getAttribute('rel'));
        $line = self::line($element, 'quoteauthor');
        $origin = (string) $element->getAttribute('data-from');
        if ($line !== null) {
            $member = $line->querySelector('a[href*="/profile/"]');
            $name = trim((string) ($member ?? $line)->textContent);
            // "Name said:", in whatever language, when nothing links to the member.
            $author = $member !== null ? $name : ($author ?: trim(preg_replace('/(?:\s+\p{L}+)?\s*:\W*$/u', '', $name) ?? $name));
            if (preg_match('~/discussion/(?:(comment)/)?(\d{1,18})~', (string) $line->querySelector('a[href*="/discussion/"]')?->getAttribute('href'), $m) === 1) {
                $origin = ($m[1] !== '' ? 'comment' : 'discussion') . ':' . $m[2];
            }
        }
        $node = new MarkupNode('quote', ['author' => $author, 'from' => $origin]);
        $this->end = '';
        $this->children($element, $node, $depth, $line);
        $this->block($node, $to);
    }

    /** What Vanilla's spoilers, and <details>, hide; under their title where they have one of their own. */
    private function spoiler(Element $element, MarkupNode $to, int $depth): void
    {
        $line = self::line($element, 'spoilertitle');
        foreach ($element->childNodes as $child) {
            if ($child instanceof Element && strtolower($child->localName) === 'summary') {
                $line = $child;
            }
        }
        $title = trim(rtrim(trim((string) $line?->textContent), ':'));
        $node = new MarkupNode('spoiler', in_array(strtolower($title), ['', 'spoiler', 'show spoiler', 'hidden content'], true) ? [] : ['title' => $title]);
        $this->end = '';
        $this->children($element, $node, $depth, $line);
        $this->block($node, $to);
    }

    /** The line within a quote or spoiler that says whose or what it is. */
    private static function line(Element $element, string $class): ?Element
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof Element && str_contains(strtolower((string) $child->getAttribute('class')), $class)) {
                return $child;
            }
        }
        return null;
    }

    private function listOf(Element $element, string $tag, int $depth): MarkupNode
    {
        $list = new MarkupNode('list', $tag === 'ol' ? ['type' => '1'] : []);
        $item = null;
        foreach ($element->childNodes as $child) {
            $isItem = $child instanceof Element && strtolower($child->localName) === 'li';
            if (!$isItem && trim((string) $child->textContent) === '') {
                continue;
            }
            // What stands between the items (a list right inside a list) belongs to the one before it.
            if ($isItem || $item === null) {
                $item = new MarkupNode('li');
                $list->append($item);
                $this->end = '';
            }
            if ($child instanceof Text) {
                $this->text($child->data, $item);
            } elseif ($child instanceof Element) {
                $isItem ? $this->children($child, $item, $depth) : $this->element($child, $item, $depth);
            }
        }
        return $list;
    }

    private function table(Element $element, MarkupNode $to, int $depth): void
    {
        $table = new MarkupNode('table');
        foreach ($element->querySelectorAll('tr') as $row) {
            // A table inside a cell is that cell's.
            if ($row->closest('table') !== $element) {
                continue;
            }
            $cells = new MarkupNode('tr');
            foreach ($row->childNodes as $cell) {
                if ($cell instanceof Element && in_array(strtolower($cell->localName), ['td', 'th'], true)) {
                    $node = new MarkupNode('td');
                    $this->end = '';
                    $this->children($cell, $node, $depth);
                    $cells->append($node);
                }
            }
            $table->append($cells);
        }
        $caption = self::line($element, 'caption') ?? $element->querySelector('caption');
        if ($caption !== null) {
            $this->lines($caption, $to, $depth, "\n\n");
        }
        $this->block($table, $to);
    }

    /** A player: the address of what it plays. */
    private function media(Element $element, MarkupNode $to, int $depth): void
    {
        $address = '';
        foreach ([$element, $element->querySelector('embed'), $element->querySelector('source'), $element->querySelector('iframe')] as $player) {
            $address = $address ?: trim((string) ($player?->getAttribute('src') ?? $player?->getAttribute('data')));
        }
        $address = str_starts_with($address, '//') ? 'https:' . $address : $address;
        if (preg_match('~^https?://~i', $address) !== 1) {
            $this->children($element, $to, $depth);
            return;
        }
        $this->block(new MarkupNode('video', ['url' => self::watchAddress($address)]), $to);
    }

    /** The page of a video on YouTube or Vimeo, from the address of its player. */
    private static function watchAddress(string $address): string
    {
        return match (true) {
            preg_match('~^https?://(?:www\.)?youtube(?:-nocookie)?\.com/(?:embed|v)/([\w-]{11})(?![\w-])~i', $address, $m) === 1 => 'https://www.youtube.com/watch?v=' . $m[1],
            preg_match('~^https?://player\.vimeo\.com/video/(\d+)~i', $address, $m) === 1 => 'https://vimeo.com/' . $m[1],
            default => $address,
        };
    }

    private function quotation(Element $element, MarkupNode $to, int $depth): void
    {
        $to->append('“');
        $this->end = 'text';
        $this->children($element, $to, $depth);
        $to->append('”');
        $this->end = 'text';
    }
}
