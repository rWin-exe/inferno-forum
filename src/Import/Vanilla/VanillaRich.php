<?php

declare(strict_types=1);

namespace Inferno\Import\Vanilla;

use Closure;
use Inferno\Import\Markup\MarkupNode;
use Inferno\Support\Value;

/**
 * What Vanilla's own editors stored, as a tree. Both formats are JSON: "Rich"
 * lists runs of text with their attributes, where the line break after a line
 * says what the line is (a heading, a quoted line, a list item); "Rich2" is a
 * tree of elements already. Mentions, files, quoted posts and what was
 * embedded from elsewhere are elements of their own in both.
 */
final class VanillaRich
{
    /** How a run of text looks, from the outside in: attribute => tag. */
    private const array LOOKS = ['link' => 'url', 'bold' => 'b', 'italic' => 'i', 'strike' => 's', 'strikethrough' => 's', 'code' => 'icode', 'code-inline' => 'icode'];
    /** Elements of Rich2 with a tag of the same meaning. */
    private const array ELEMENTS = [
        'h1' => 'h2', 'h2' => 'h2', 'h3' => 'h3', 'h4' => 'h4', 'h5' => 'h5', 'h6' => 'h6', 'blockquote' => 'quote', 'spoiler' => 'spoiler',
        'ul' => 'list', 'ol' => 'list', 'li' => 'li', 'table' => 'table', 'tr' => 'tr', 'td' => 'td', 'th' => 'td', 'hr' => 'hr',
    ];

    /**
     * @param Closure(string, string): MarkupNode $quoted what a quoted post says, from its text and the format of it
     */
    public function __construct(private readonly Closure $quoted)
    {
    }

    /** The tree of a stored text; null when it is neither format. */
    public function parse(string $json): ?MarkupNode
    {
        $data = json_decode(trim($json), true);
        if (!is_array($data)) {
            return null;
        }
        $data = $data['ops'] ?? $data;
        $items = array_map(Value::map(...), Value::list($data));
        if ($items === []) {
            return new MarkupNode();
        }
        return array_any($items, static fn (array $item): bool => array_key_exists('insert', $item)) ? $this->delta($items) : $this->elements($items);
    }

    // Rich

    /**
     * @param list<array<string, mixed>> $operations
     */
    private function delta(array $operations): MarkupNode
    {
        /** @var list<array{kind: string, depth: int, ordered: bool, content: list<MarkupNode|string>}> $lines */
        $lines = [];
        $runs = [];
        foreach ($operations as $operation) {
            $attributes = Value::map($operation['attributes'] ?? []);
            $insert = $operation['insert'] ?? '';
            if (is_string($insert)) {
                foreach (explode("\n", $insert) as $index => $part) {
                    if ($index > 0) {
                        $lines[] = self::line($attributes, $runs);
                        $runs = [];
                    }
                    if ($part !== '') {
                        $runs[] = [$part, $attributes];
                    }
                }
                continue;
            }
            [$node, $inline] = $this->inserted(Value::map($insert));
            if ($node === null) {
                continue;
            }
            if ($inline) {
                $runs[] = [$node, $attributes];
                continue;
            }
            // Something of its own ends the line before it.
            if ($runs !== []) {
                $lines[] = self::line([], $runs);
                $runs = [];
            }
            $lines[] = ['kind' => 'embed', 'depth' => 0, 'ordered' => false, 'content' => [$node]];
        }
        if ($runs !== []) {
            $lines[] = self::line([], $runs);
        }
        return self::joined($lines);
    }

    /**
     * A line and what it is, which the attributes of the line break after it say.
     *
     * @param array<string, mixed> $attributes
     * @param list<array{MarkupNode|string, array<string, mixed>}> $runs
     * @return array{kind: string, depth: int, ordered: bool, content: list<MarkupNode|string>}
     */
    private static function line(array $attributes, array $runs): array
    {
        $list = $attributes['list'] ?? null;
        $about = Value::map($list);
        $header = $attributes['header'] ?? null;
        $level = is_array($header) ? Value::int($header['level'] ?? 2) : Value::int($header ?? 0);
        $kind = match (true) {
            $level > 0 => 'h' . max(2, min(6, $level)),
            $list !== null => 'list',
            isset($attributes['blockquote-line']) || isset($attributes['blockquote']) => 'quote',
            isset($attributes['spoiler-line']) || isset($attributes['spoiler']) => 'spoiler',
            isset($attributes['code-block']) || isset($attributes['codeBlock']) => 'code',
            default => '',
        };
        return [
            'kind' => $kind,
            'depth' => max(0, min(20, Value::int($about['depth'] ?? $attributes['indent'] ?? 0))),
            'ordered' => Value::string($about['type'] ?? (is_string($list) ? $list : '')) === 'ordered',
            'content' => self::looks($runs),
        ];
    }

    /**
     * Lines of one kind that follow each other belong together: one quote,
     * one list, one block of code.
     *
     * @param list<array{kind: string, depth: int, ordered: bool, content: list<MarkupNode|string>}> $lines
     */
    private static function joined(array $lines): MarkupNode
    {
        $root = new MarkupNode();
        $count = count($lines);
        for ($i = 0; $i < $count;) {
            $kind = $lines[$i]['kind'];
            if (!in_array($kind, ['quote', 'spoiler', 'code', 'list'], true)) {
                $to = $kind === '' || $kind === 'embed' ? $root : new MarkupNode($kind);
                self::fill($to, $lines[$i]['content']);
                $to === $root ? $root->append("\n") : $root->append($to);
                $i++;
                continue;
            }
            $same = [];
            while ($i < $count && $lines[$i]['kind'] === $kind) {
                $same[] = $lines[$i++];
            }
            if ($kind === 'list') {
                for ($at = 0; isset($same[$at]);) {
                    $root->append(self::nested($same, $at, 0));
                }
                continue;
            }
            $node = new MarkupNode($kind);
            foreach ($same as $index => $line) {
                $node->append($index > 0 ? "\n" : '');
                self::fill($node, $line['content']);
            }
            $root->append($node);
        }
        return $root;
    }

    /**
     * The items of a list from $at on, with the deeper ones inside the item before them.
     *
     * @param list<array{kind: string, depth: int, ordered: bool, content: list<MarkupNode|string>}> $items
     */
    private static function nested(array $items, int &$at, int $depth): MarkupNode
    {
        $ordered = $items[$at]['ordered'] ?? false;
        $list = new MarkupNode('list', $ordered ? ['type' => '1'] : []);
        $item = null;
        while (isset($items[$at]) && ($items[$at]['depth'] >= $depth)) {
            if ($items[$at]['depth'] > $depth && $item !== null) {
                $item->append(self::nested($items, $at, $depth + 1));
                continue;
            }
            if ($items[$at]['ordered'] !== $ordered) {
                break;
            }
            $item = new MarkupNode('li');
            self::fill($item, $items[$at]['content']);
            $list->append($item);
            $at++;
        }
        return $list;
    }

    /**
     * What is not text: a mention or an emoji within a line, or something of its own.
     *
     * @param array<string, mixed> $insert
     * @return array{MarkupNode|string|null, bool} and whether it stands within a line
     */
    private function inserted(array $insert): array
    {
        if (isset($insert['mention'])) {
            return [self::mention(Value::map($insert['mention'])), true];
        }
        if (isset($insert['emoji'])) {
            return [Value::string(Value::map($insert['emoji'])['emojiChar'] ?? ''), true];
        }
        if (isset($insert['image']) && is_string($insert['image'])) {
            return [new MarkupNode('img', ['src' => $insert['image']]), true];
        }
        $embed = Value::map($insert['embed-external'] ?? null);
        $data = Value::map($embed['data'] ?? null);
        // Before what a link leads to was loaded, only its address was there.
        $data['url'] ??= Value::map($embed['loaderData'] ?? null)['link'] ?? '';
        return [$this->embedded($data), false];
    }

    // Rich2

    /**
     * @param list<array<string, mixed>> $items
     */
    private function elements(array $items): MarkupNode
    {
        $root = new MarkupNode();
        $this->into($root, $items);
        return $root;
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function into(MarkupNode $to, array $items): void
    {
        $runs = [];
        foreach ($items as $item) {
            if (isset($item['text'])) {
                $runs[] = [Value::string($item['text']), $item];
                continue;
            }
            $type = Value::string($item['type'] ?? '');
            if ($type === 'a' || $type === '@' || $type === 'rich_embed_inline' || $type === 'legacy_emoji_image') {
                array_push($runs, ...$this->withinLine($type, $item));
                continue;
            }
            self::fill($to, self::looks($runs));
            $runs = [];
            $this->element($type, $item, $to);
        }
        self::fill($to, self::looks($runs));
    }

    /**
     * An element, always apart from what follows it.
     *
     * @param array<string, mixed> $item
     */
    private function element(string $type, array $item, MarkupNode $to): void
    {
        $children = array_map(Value::map(...), Value::list($item['children'] ?? []));
        if ($type === 'code_block' || $type === 'codeblock') {
            $node = new MarkupNode('code', ['lang' => Value::string($item['lang'] ?? '')]);
            $node->append(implode("\n", array_map(self::words(...), $children)));
            $to->append($node);
            return;
        }
        if ($type === 'rich_embed_card') {
            $data = Value::map($item['embedData'] ?? null);
            $data['url'] ??= $item['url'] ?? '';
            $data['embedType'] ??= $item['dataSourceType'] ?? '';
            $to->append($this->embedded($data) ?? '');
            $to->append("\n");
            return;
        }
        $tag = self::ELEMENTS[$type] ?? null;
        if ($tag !== null) {
            $node = new MarkupNode($tag, $type === 'ol' ? ['type' => '1'] : []);
            $this->into($node, $children);
            $to->append($node);
            return;
        }
        // Paragraphs, the lines of a quote and of a list item, the parts of a table, and what later versions added.
        $this->into($to, $children);
        if (!in_array($type, ['', 'lic', 'thead', 'tbody', 'tfoot'], true)) {
            $to->append("\n");
        }
    }

    /**
     * @param array<string, mixed> $item
     * @return list<array{MarkupNode|string, array<string, mixed>}> runs of text
     */
    private function withinLine(string $type, array $item): array
    {
        if ($type === '@') {
            return [[self::mention($item), []]];
        }
        if ($type === 'legacy_emoji_image') {
            return [[Value::string(Value::map($item['attributes'] ?? null)['alt'] ?? ''), []]];
        }
        $address = Value::string($item['url'] ?? '');
        if ($type === 'rich_embed_inline') {
            $name = Value::string(Value::map($item['embedData'] ?? null)['name'] ?? '');
            return [[$name !== '' ? $name : $address, ['link' => $address]]];
        }
        $runs = [];
        foreach (array_map(Value::map(...), Value::list($item['children'] ?? [])) as $child) {
            $runs[] = [self::words($child), ['link' => $address] + $child];
        }
        return $runs;
    }

    /**
     * The text of an element, without any looks.
     *
     * @param array<string, mixed> $item
     */
    private static function words(array $item): string
    {
        return isset($item['text'])
            ? Value::string($item['text'])
            : implode('', array_map(static fn (mixed $child): string => self::words(Value::map($child)), Value::list($item['children'] ?? [])));
    }

    // Both

    /**
     * Runs of text with their looks. Neighbours that share one share the tag
     * for it, so that bold text with a word in italics stays one bold text.
     *
     * @param list<array{MarkupNode|string, array<string, mixed>}> $runs
     * @param list<string>|null $looks those still to give, from the outside in
     * @return list<MarkupNode|string>
     */
    private static function looks(array $runs, ?array $looks = null): array
    {
        $looks ??= array_keys(self::LOOKS);
        $look = array_shift($looks);
        if ($look === null) {
            return array_column($runs, 0);
        }
        $out = [];
        $count = count($runs);
        for ($i = 0; $i < $count;) {
            $value = self::look($runs[$i][1], $look);
            $same = [];
            while ($i < $count && self::look($runs[$i][1], $look) === $value) {
                $same[] = $runs[$i++];
            }
            $children = self::looks($same, $looks);
            if ($value === '') {
                array_push($out, ...$children);
                continue;
            }
            $node = new MarkupNode(self::LOOKS[$look] ?? null, $look === 'link' ? ['url' => $value] : []);
            self::fill($node, $children);
            $out[] = $node;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return string the address of a link, "1" for other looks that are on, else ""
     */
    private static function look(array $attributes, string $look): string
    {
        $value = $attributes[$look] ?? null;
        return $look === 'link' ? (is_string($value) ? trim($value) : '') : ($value === true || $value === 1 || $value === 'true' ? '1' : '');
    }

    /**
     * @param list<MarkupNode|string> $children
     */
    private static function fill(MarkupNode $node, array $children): void
    {
        foreach ($children as $child) {
            $node->append($child);
        }
    }

    /**
     * @param array<string, mixed> $mention
     */
    private static function mention(array $mention): MarkupNode
    {
        return new MarkupNode('mention', ['name' => Value::string($mention['name'] ?? ''), 'member' => (string) Value::int($mention['userID'] ?? 0)]);
    }

    /**
     * What a post shows from elsewhere: an image, a file, a quoted post, or
     * the address of a page or video. What it is about was in "attributes"
     * at first, and beside the address later.
     *
     * @param array<string, mixed> $data
     */
    private function embedded(array $data): ?MarkupNode
    {
        $about = Value::map($data['attributes'] ?? null) + $data;
        $address = Value::string($data['url'] ?? '');
        $file = (string) Value::int($about['mediaID'] ?? 0);
        switch (strtolower(Value::string($data['embedType'] ?? $data['type'] ?? ''))) {
            case 'quote':
                return $this->quote($about, $address);
            case 'image':
                return $address !== '' ? new MarkupNode('img', ['src' => $address, 'alt' => Value::string($about['name'] ?? ''), 'media' => $file]) : null;
            case 'file':
                return new MarkupNode('file', ['url' => $address, 'name' => Value::string($about['name'] ?? $data['name'] ?? ''), 'media' => $file]);
            default:
                return $address !== '' ? new MarkupNode('video', ['url' => $address]) : null;
        }
    }

    /**
     * @param array<string, mixed> $about
     */
    private function quote(array $about, string $address): ?MarkupNode
    {
        $kind = strtolower(Value::string($about['recordType'] ?? (isset($about['commentID']) ? 'comment' : 'discussion')));
        $id = Value::int($about['recordID'] ?? $about['commentID'] ?? $about['discussionID'] ?? 0);
        $text = $about['bodyRaw'] ?? '';
        $text = is_array($text) ? (string) json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : Value::string($text);
        $looked = Value::string($about['body'] ?? '');
        $format = Value::string($about['format'] ?? 'Rich');
        // How it looked, where only that was kept, and for Markdown, which is no tree.
        $said = $looked !== '' && ($text === '' || strtolower($format) === 'markdown') ? ($this->quoted)($looked, 'Wysiwyg') : ($this->quoted)($text, $format);
        if (trim($said->text()) === '' && $said->children === []) {
            return $address !== '' ? new MarkupNode('video', ['url' => $address]) : null;
        }
        $node = new MarkupNode('quote', [
            'author' => Value::string(Value::map($about['insertUser'] ?? null)['name'] ?? ''),
            'from' => $id > 0 ? $kind . ':' . $id : '',
        ]);
        self::fill($node, $said->children);
        return $node;
    }
}
