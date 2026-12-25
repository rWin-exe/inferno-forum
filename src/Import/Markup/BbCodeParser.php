<?php

declare(strict_types=1);

namespace Inferno\Import\Markup;

/**
 * Reads BBCode as the established forums store it (MyBB, SMF, phpBB before
 * 3.2) into a MarkupNode tree. It is forgiving the way those forums are:
 * a tag that is never closed stays text, a closing tag without its opening
 * one disappears, and tags closed in the wrong order are closed together.
 */
final class BbCodeParser
{
    /** Tags whose content is taken as it is, without looking for tags inside. */
    private const array VERBATIM = ['code', 'php', 'html', 'noparse', 'nobbc', 'pre', 'icode', 'c', 'tt'];

    /** Tags that stand alone, without a closing tag. */
    private const array STANDALONE = ['hr', 'br', 'attachment', 'attach', 'attachimg', 'attachurl', 'attachmini', 'attachthumb'];

    /** Tags that may be closed, but need not be: their closing tag is consumed if it follows. */
    private const array OPTIONALLY_CLOSED = ['attachment', 'attach'];

    private const array KNOWN = [
        'b', 'i', 'u', 's', 'strike', 'del', 'ins', 'em', 'strong', 'sup', 'sub', 'color', 'colour', 'size', 'font',
        'highlight', 'glow', 'shadow', 'move', 'marquee', 'align', 'left', 'center', 'right', 'justify', 'indent',
        'rtl', 'ltr', 'url', 'iurl', 'ftp', 'email', 'img', 'quote', 'code', 'php', 'html', 'noparse', 'nobbc',
        'pre', 'icode', 'c', 'tt', 'list', 'li', '*', 'hr', 'br', 'spoiler', 'hide', 'youtube', 'video', 'media',
        'flash', 'table', 'tr', 'td', 'th', 'attachment', 'attach', 'attachimg', 'attachurl', 'attachmini', 'attachthumb',
        'me', 'abbr', 'acronym', 'time', 'heading', 'h1', 'h2', 'h3',
    ];

    /**
     * @param list<string> $tags tags of one forum software beyond the common ones (SMF's [member])
     */
    public function __construct(private readonly array $tags = [])
    {
    }

    /** Mark-up that SMF, MyBB and phpBB 3.0 store HTML-escaped, with line breaks as <br />. */
    public static function fromStoredHtml(string $text): string
    {
        $text = preg_replace('~<br\s*/?>~i', "\n", $text) ?? $text;
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public function parse(string $bbcode): MarkupNode
    {
        $bbcode = str_replace(["\r\n", "\r"], "\n", $bbcode);
        $root = new MarkupNode();
        /** @var list<MarkupNode> $stack */
        $stack = [$root];
        $offset = 0;
        $length = strlen($bbcode);

        while ($offset < $length && preg_match('~\[(/?)(\*|[a-z][a-z0-9]*)((?:=|\s)[^\]\n]*)?\]~i', $bbcode, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$whole, $start] = $m[0];
            self::top($stack)->append(substr($bbcode, $offset, $start - $offset));
            $offset = $start + strlen($whole);
            $name = strtolower($m[2][0]);
            $closing = $m[1][0] === '/';
            $current = self::top($stack);

            if (!in_array($name, self::KNOWN, true) && !in_array($name, $this->tags, true)) {
                $current->append($whole);
                continue;
            }

            if ($closing) {
                $this->close($stack, $name === '*' ? 'li' : $name);
                continue;
            }

            if (in_array($name, self::VERBATIM, true)) {
                $end = stripos($bbcode, "[/{$name}]", $offset);
                if ($end === false) {
                    $current->append($whole);
                    continue;
                }
                $node = new MarkupNode($name, self::attributes($m[3][0] ?? ''), $whole);
                $node->append(substr($bbcode, $offset, $end - $offset));
                $current->append($node);
                $offset = $end + strlen("[/{$name}]");
                continue;
            }

            if ($name === '*' || $name === 'li') {
                // An item closes the previous one; outside a list it is just text.
                if ($current->tag === 'li') {
                    array_pop($stack);
                    $current = self::top($stack);
                }
                if ($current->tag !== 'list') {
                    $current->append($whole);
                    continue;
                }
                $item = new MarkupNode('li', [], $whole);
                $current->append($item);
                $stack[] = $item;
                continue;
            }

            $node = new MarkupNode($name, self::attributes($m[3][0] ?? ''), $whole);
            if (in_array($name, self::STANDALONE, true)) {
                if (in_array($name, self::OPTIONALLY_CLOSED, true) && ($end = stripos($bbcode, "[/{$name}]", $offset)) !== false
                    && !str_contains(substr($bbcode, $offset, $end - $offset), '[')) {
                    $node->append(substr($bbcode, $offset, $end - $offset));
                    $offset = $end + strlen("[/{$name}]");
                }
                $current->append($node);
                continue;
            }
            $current->append($node);
            $stack[] = $node;
        }
        self::top($stack)->append(substr($bbcode, $offset));

        // Tags never closed were text after all (lists and items aside, which forums close for you).
        while (count($stack) > 1) {
            $node = array_pop($stack);
            if ($node->tag === 'li' || $node->tag === 'list') {
                continue;
            }
            $parent = self::top($stack);
            self::unwrap($parent, $node);
        }
        return $root;
    }

    /**
     * The innermost open node. The root is never closed, so there always is one.
     *
     * @param list<MarkupNode> $stack
     */
    private static function top(array $stack): MarkupNode
    {
        return $stack[count($stack) - 1] ?? throw new \LogicException('The BBCode parser lost its root node.');
    }

    /**
     * Closes the innermost open tag of this name, and any opened inside it.
     *
     * @param list<MarkupNode> $stack
     */
    private function close(array &$stack, string $name): void
    {
        for ($i = count($stack) - 1; $i > 0; $i--) {
            if ($stack[$i]->tag === $name || ($name === 'list' && $stack[$i]->tag === 'list')) {
                array_splice($stack, $i);
                return;
            }
        }
        // A closing tag without its opening one is dropped.
    }

    /** Replaces a node by its opening tag as text, followed by its children. */
    private static function unwrap(MarkupNode $parent, MarkupNode $node): void
    {
        $index = array_search($node, $parent->children, true);
        if ($index === false) {
            return;
        }
        $replacement = new MarkupNode();
        $replacement->append($node->source);
        foreach ($node->children as $child) {
            $replacement->append($child);
        }
        array_splice($parent->children, (int) $index, 1, $replacement->children);
        // Neighbouring text pieces belong together again.
        $merged = new MarkupNode();
        foreach ($parent->children as $child) {
            $merged->append($child);
        }
        $parent->children = $merged->children;
    }

    /**
     * Attributes of an opening tag: "=value" becomes "default"; key=value pairs
     * follow, quoted or not (unquoted values run up to the next " key=").
     *
     * @return array<string, string>
     */
    public static function attributes(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $attributes = [];
        if (preg_match_all('~(?:^|\s+)(?:([a-z_]+)=|=)(?:"([^"]*)"|\'([^\']*)\'|&quot;(.*?)&quot;|((?:(?!\s+[a-z_]+=).)*))~is', $raw, $pairs, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) > 0) {
            foreach ($pairs as $pair) {
                $key = ($pair[1] ?? '') !== '' ? strtolower($pair[1]) : 'default';
                // Exactly one of the quoted or bare forms matched.
                $value = $pair[2] ?? $pair[3] ?? $pair[4] ?? $pair[5] ?? '';
                $attributes[$key] ??= trim($value);
            }
        }
        return $attributes;
    }
}
