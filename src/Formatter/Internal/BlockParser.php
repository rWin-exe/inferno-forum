<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

/**
 * Line-oriented block parser for Markdown+.
 *
 * Supported: paragraphs, ATX headings, fenced code, rules, blockquotes,
 * bullet/ordered/task lists, GFM tables and the forum blocks [quote] and
 * [spoiler]. Container nesting is capped at MAX_DEPTH; deeper markup is
 * treated as text. Forum tags are paired by a single fence-aware pre-scan
 * per container (stack based), so unbalanced tags never cause quadratic
 * re-scanning.
 *
 * @internal
 */
final class BlockParser
{
    public const int MAX_DEPTH = 6;
    private const int MAX_TABLE_COLUMNS = 64;
    /**
     * Table cells per document. Short rows are padded to the header width, so
     * without a budget a few bytes per row ("|\n") would expand into dozens of
     * cells each — a memory and output amplification (cf. CVE-2023-24824).
     */
    public const int MAX_TABLE_CELLS = 5000;

    private int $tableCells = 0;
    private const int MAX_TAG_LINE = 300;

    public function __construct(private readonly InlineParser $inline)
    {
    }

    public function parse(string $source, bool $inlineOnly = false): Node
    {
        $document = new Node(NodeType::Document);
        $lines = array_map(self::expandLeadingTabs(...), explode("\n", $source));
        $this->tableCells = 0;

        if ($inlineOnly) {
            $this->parseParagraphs($document, $lines);
        } else {
            $this->parseBlocks($document, $lines, 0);
        }
        return $document;
    }

    /**
     * Pairs [quote]/[spoiler] tag lines.
     *
     * @param list<string> $lines
     * @return array{0: array<int, int>, 1: array<int, string>, 2: list<int>} matches (open => close),
     *         unmatched openers (line => tag), unmatched closers
     */
    public static function scanTags(array $lines): array
    {
        $matches = [];
        $stacks = ['quote' => [], 'spoiler' => []];
        $strayClosers = [];
        $fence = null;

        foreach ($lines as $i => $line) {
            if ($fence !== null) {
                if (self::closesFence($line, $fence)) {
                    $fence = null;
                }
                continue;
            }
            $fence = self::fenceOpen($line);
            if ($fence !== null) {
                continue;
            }
            if (self::indent($line) > 3) {
                continue;
            }
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed[0] !== '[' || strlen($trimmed) > self::MAX_TAG_LINE) {
                continue;
            }
            if (preg_match('~^\[/(quote|spoiler)\]$~i', $trimmed, $m) === 1) {
                $tag = strtolower($m[1]);
                if ($stacks[$tag] !== []) {
                    $matches[array_pop($stacks[$tag])] = $i;
                } else {
                    $strayClosers[] = $i;
                }
                continue;
            }
            $open = self::openTag($trimmed);
            if ($open !== null) {
                $stacks[$open['tag']][] = $i;
            }
        }

        $unmatched = [];
        foreach ($stacks as $tag => $openers) {
            foreach ($openers as $line) {
                $unmatched[$line] = $tag;
            }
        }
        ksort($unmatched);
        return [$matches, $unmatched, $strayClosers];
    }

    /**
     * @return array{tag: 'quote', name: string, post: ?int}|array{tag: 'spoiler', title: string}|null
     */
    public static function openTag(string $trimmed): ?array
    {
        if (strlen($trimmed) > self::MAX_TAG_LINE) {
            return null;
        }
        if (preg_match('~^\[quote(?:=(?:"([^"\]\n]{0,100})"|([^\s"\]]{1,100})))?(?:\s+post="?(\d{1,10})"?)?\s*\]$~i', $trimmed, $m) === 1) {
            $name = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
            return ['tag' => 'quote', 'name' => trim($name), 'post' => ($m[3] ?? '') !== '' ? (int) $m[3] : null];
        }
        if (preg_match('~^\[spoiler(?:=(?:"([^"\n]{0,100})"|([^\]\n]{1,100})))?\]$~i', $trimmed, $m) === 1) {
            $title = ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
            return ['tag' => 'spoiler', 'title' => trim($title)];
        }
        return null;
    }

    /**
     * @return array{char: string, length: int, indent: int, lang: string}|null
     */
    public static function fenceOpen(string $line): ?array
    {
        $indent = self::indent($line);
        if ($indent > 3) {
            return null;
        }
        $char = $line[$indent] ?? '';
        if ($char !== '`' && $char !== '~') {
            return null;
        }
        $length = strspn($line, $char, $indent);
        if ($length < 3) {
            return null;
        }
        $info = trim(substr($line, $indent + $length));
        if ($char === '`' && str_contains($info, '`')) {
            return null;
        }
        $lang = strtolower(preg_split('/[ \t]+/', $info, 2)[0] ?? '');
        if (preg_match('/^[a-z0-9_+\-]{1,20}$/', $lang) !== 1) {
            $lang = '';
        }
        return ['char' => $char, 'length' => $length, 'indent' => $indent, 'lang' => $lang];
    }

    /**
     * @param array{char: string, length: int, indent: int, lang: string} $fence
     */
    public static function closesFence(string $line, array $fence): bool
    {
        $indent = self::indent($line);
        if ($indent > 3) {
            return false;
        }
        $length = strspn($line, $fence['char'], $indent);
        return $length >= $fence['length'] && trim(substr($line, $indent + $length)) === '';
    }

    public static function indent(string $line): int
    {
        return strspn($line, ' ');
    }

    // ---------------------------------------------------------------------

    /**
     * @param list<string> $lines
     */
    private function parseBlocks(Node $parent, array $lines, int $depth): void
    {
        $count = count($lines);
        [$tags] = self::scanTags($lines);
        $paragraph = [];
        $i = 0;

        while ($i < $count) {
            $line = $lines[$i];

            if (self::isBlank($line)) {
                $this->flushParagraph($parent, $paragraph);
                $i++;
                continue;
            }

            if (self::indent($line) < 4) {
                $fence = self::fenceOpen($line);
                if ($fence !== null) {
                    $this->flushParagraph($parent, $paragraph);
                    $code = [];
                    for ($i++; $i < $count && !self::closesFence($lines[$i], $fence); $i++) {
                        $strip = min($fence['indent'], self::indent($lines[$i]));
                        $code[] = substr($lines[$i], $strip);
                    }
                    $i++;
                    $parent->appendChild(new Node(NodeType::CodeBlock, implode("\n", $code), ['lang' => $fence['lang']]));
                    continue;
                }

                if (isset($tags[$i]) && $depth < self::MAX_DEPTH && ($tag = self::openTag(trim($line))) !== null) {
                    $this->flushParagraph($parent, $paragraph);
                    $close = $tags[$i];
                    $node = $tag['tag'] === 'quote'
                        ? new Node(NodeType::Quote, '', ['name' => $tag['name'], 'post' => $tag['post']])
                        : new Node(NodeType::Spoiler, '', ['title' => $tag['title']]);
                    $this->parseBlocks($node, array_slice($lines, $i + 1, $close - $i - 1), $depth + 1);
                    $parent->appendChild($node);
                    $i = $close + 1;
                    continue;
                }

                $heading = self::heading($line);
                if ($heading !== null) {
                    $this->flushParagraph($parent, $paragraph);
                    $node = new Node(NodeType::Heading, '', ['level' => $heading['level']]);
                    $this->inline->parse($heading['text'], $node);
                    $parent->appendChild($node);
                    $i++;
                    continue;
                }

                if (self::isRule($line)) {
                    $this->flushParagraph($parent, $paragraph);
                    $parent->appendChild(new Node(NodeType::Rule));
                    $i++;
                    continue;
                }

                if (self::isQuoteLine($line) && $depth < self::MAX_DEPTH) {
                    $this->flushParagraph($parent, $paragraph);
                    $quoted = [];
                    while ($i < $count && self::isQuoteLine($lines[$i])) {
                        $rest = substr($lines[$i], self::indent($lines[$i]) + 1);
                        $quoted[] = str_starts_with($rest, ' ') ? substr($rest, 1) : $rest;
                        $i++;
                    }
                    $node = new Node(NodeType::Blockquote);
                    $this->parseBlocks($node, array_map(self::expandLeadingTabs(...), $quoted), $depth + 1);
                    $parent->appendChild($node);
                    continue;
                }

                $marker = self::listMarker($line);
                if ($marker !== null && $depth < self::MAX_DEPTH
                    && ($paragraph === [] || (!$marker['empty'] && ($marker['ordered'] === false || $marker['start'] === 1)))) {
                    $this->flushParagraph($parent, $paragraph);
                    $i = $this->parseList($parent, $lines, $i, $depth);
                    continue;
                }

                if (str_contains($line, '|')) {
                    $table = $this->table($lines, $i);
                    if ($table !== null) {
                        $this->flushParagraph($parent, $paragraph);
                        $parent->appendChild($table[0]);
                        $i = $table[1];
                        continue;
                    }
                }
            }

            $paragraph[] = trim($line, " \t");
            $i++;
        }

        $this->flushParagraph($parent, $paragraph);
    }

    /**
     * Signature mode: only paragraphs separated by blank lines.
     *
     * @param list<string> $lines
     */
    private function parseParagraphs(Node $parent, array $lines): void
    {
        $paragraph = [];
        foreach ($lines as $line) {
            if (self::isBlank($line)) {
                $this->flushParagraph($parent, $paragraph);
            } else {
                $paragraph[] = trim($line, " \t");
            }
        }
        $this->flushParagraph($parent, $paragraph);
    }

    /**
     * @param list<string> $lines
     */
    private function flushParagraph(Node $parent, array &$lines): void
    {
        if ($lines === []) {
            return;
        }
        $paragraph = new Node(NodeType::Paragraph);
        $this->inline->parse(implode("\n", $lines), $paragraph);
        $parent->appendChild($paragraph);
        $lines = [];
    }

    /**
     * @param list<string> $lines
     */
    private function parseList(Node $parent, array $lines, int $i, int $depth): int
    {
        $count = count($lines);
        $first = self::listMarker($lines[$i]);
        \assert($first !== null);

        $list = new Node($first['ordered'] ? NodeType::OrderedList : NodeType::BulletList, '', ['start' => $first['start']]);
        $loose = false;

        while ($i < $count) {
            $marker = self::listMarker($lines[$i]);
            if ($marker === null || $marker['ordered'] !== $first['ordered'] || $marker['char'] !== $first['char'] || self::isRule($lines[$i])) {
                break;
            }

            $itemLines = [$marker['content']];
            $width = $marker['contentIndent'];
            $previousBlank = false;
            for ($i++; $i < $count; $i++) {
                $line = $lines[$i];
                if (self::isBlank($line)) {
                    // An item may start with at most one blank line.
                    if ($marker['empty'] && count($itemLines) === 1) {
                        break;
                    }
                    $itemLines[] = '';
                    $previousBlank = true;
                    continue;
                }
                if (self::indent($line) >= $width) {
                    $itemLines[] = substr($line, $width);
                    $previousBlank = false;
                    continue;
                }
                if ($previousBlank || self::listMarker($line) !== null || self::startsBlock($line)) {
                    break;
                }
                $itemLines[] = trim($line, " \t"); // lazy paragraph continuation
            }

            $trailingBlanks = 0;
            while ($itemLines !== [] && end($itemLines) === '') {
                array_pop($itemLines);
                $trailingBlanks++;
            }
            if (in_array('', $itemLines, true)) {
                $loose = true;
            }

            $item = new Node(NodeType::ListItem);
            if ($itemLines !== [] && preg_match('/^\[([ xX])\](?=\s|$)/', $itemLines[0], $m) === 1) {
                $item->attrs['task'] = true;
                $item->attrs['checked'] = $m[1] !== ' ';
                $itemLines[0] = ltrim(substr($itemLines[0], 3));
            }
            $this->parseBlocks($item, array_map(self::expandLeadingTabs(...), $itemLines), $depth + 1);
            $list->appendChild($item);

            if ($trailingBlanks > 0) {
                $next = $i < $count ? self::listMarker($lines[$i]) : null;
                if ($next !== null && $next['ordered'] === $first['ordered'] && $next['char'] === $first['char'] && !self::isRule($lines[$i])) {
                    $loose = true;
                } else {
                    break;
                }
            }
        }

        $list->attrs['tight'] = !$loose;
        $parent->appendChild($list);
        return $i;
    }

    /**
     * @param list<string> $lines
     * @return array{0: Node, 1: int}|null table node and the index after it
     */
    private function table(array $lines, int $i): ?array
    {
        $delimiter = $lines[$i + 1] ?? null;
        if ($delimiter === null || !str_contains($delimiter, '-') || self::indent($lines[$i]) > 3) {
            return null;
        }
        $aligns = self::delimiterRow($delimiter);
        if ($aligns === null) {
            return null;
        }
        $header = self::splitRow($lines[$i]);
        if (count($header) !== count($aligns) || $this->tableCells + count($aligns) > self::MAX_TABLE_CELLS) {
            return null;
        }
        $this->tableCells += count($aligns);

        $table = new Node(NodeType::Table, '', ['aligns' => $aligns]);
        $table->appendChild($this->tableRow($header, $aligns, true));

        $count = count($lines);
        for ($j = $i + 2; $j < $count; $j++) {
            $line = $lines[$j];
            if (self::isBlank($line) || !str_contains($line, '|') || self::startsBlock($line)) {
                break;
            }
            if ($this->tableCells + count($aligns) > self::MAX_TABLE_CELLS) {
                break; // budget spent: the remaining lines are rendered as ordinary text
            }
            $this->tableCells += count($aligns);
            $table->appendChild($this->tableRow(self::splitRow($line), $aligns, false));
        }
        return [$table, $j];
    }

    /**
     * @param list<string> $cells
     * @param list<string> $aligns
     */
    private function tableRow(array $cells, array $aligns, bool $header): Node
    {
        $row = new Node(NodeType::TableRow, '', ['header' => $header]);
        foreach ($aligns as $index => $align) {
            $cell = new Node(NodeType::TableCell, '', ['align' => $align, 'header' => $header]);
            $this->inline->parse($cells[$index] ?? '', $cell);
            $row->appendChild($cell);
        }
        return $row;
    }

    /**
     * @return list<string>|null alignments ('', 'left', 'center', 'right')
     */
    private static function delimiterRow(string $line): ?array
    {
        $line = trim($line);
        if ($line === '' || strlen($line) > 4096) {
            return null;
        }
        if ($line[0] === '|') {
            $line = substr($line, 1);
        }
        if (str_ends_with($line, '|')) {
            $line = substr($line, 0, -1);
        }
        $cells = explode('|', $line);
        if (count($cells) > self::MAX_TABLE_COLUMNS) {
            return null;
        }
        $aligns = [];
        foreach ($cells as $cell) {
            if (preg_match('/^(:?)-+(:?)$/', trim($cell), $m) !== 1) {
                return null;
            }
            $aligns[] = match (true) {
                $m[1] === ':' && $m[2] === ':' => 'center',
                $m[2] === ':' => 'right',
                $m[1] === ':' => 'left',
                default => '',
            };
        }
        return $aligns;
    }

    /**
     * @return list<string>
     */
    private static function splitRow(string $line): array
    {
        $line = trim($line);
        if (str_starts_with($line, '|')) {
            $line = substr($line, 1);
        }
        if (str_ends_with($line, '|') && !str_ends_with($line, '\\|')) {
            $line = substr($line, 0, -1);
        }

        $cells = [];
        $current = '';
        $length = strlen($line);
        for ($k = 0; $k < $length; $k++) {
            $char = $line[$k];
            if ($char === '\\' && ($line[$k + 1] ?? '') === '|') {
                $current .= '|';
                $k++;
            } elseif ($char === '|') {
                $cells[] = trim($current);
                $current = '';
                if (count($cells) >= self::MAX_TABLE_COLUMNS) {
                    return $cells;
                }
            } else {
                $current .= $char;
            }
        }
        $cells[] = trim($current);
        return $cells;
    }

    /**
     * @return array{level: int, text: string}|null
     */
    private static function heading(string $line): ?array
    {
        $indent = self::indent($line);
        $level = strspn($line, '#', $indent);
        if ($level < 1 || $level > 6) {
            return null;
        }
        $rest = substr($line, $indent + $level);
        if ($rest !== '' && $rest[0] !== ' ' && $rest[0] !== "\t") {
            return null;
        }
        $text = trim($rest, " \t");
        $withoutClosing = rtrim($text, '#');
        if ($withoutClosing === '') {
            $text = '';
        } elseif ($withoutClosing !== $text && (str_ends_with($withoutClosing, ' ') || str_ends_with($withoutClosing, "\t"))) {
            $text = rtrim($withoutClosing, " \t");
        }
        return ['level' => $level, 'text' => $text];
    }

    private static function isRule(string $line): bool
    {
        if (self::indent($line) > 3) {
            return false;
        }
        $compact = str_replace([' ', "\t"], '', $line);
        if (strlen($compact) < 3) {
            return false;
        }
        $char = $compact[0];
        return ($char === '-' || $char === '*' || $char === '_') && strspn($compact, $char) === strlen($compact);
    }

    private static function isQuoteLine(string $line): bool
    {
        $indent = self::indent($line);
        return $indent < 4 && ($line[$indent] ?? '') === '>';
    }

    /**
     * @return array{ordered: bool, char: string, start: int, contentIndent: int, content: string, empty: bool}|null
     */
    private static function listMarker(string $line): ?array
    {
        $indent = self::indent($line);
        if ($indent > 3) {
            return null;
        }
        $char = $line[$indent] ?? '';
        if ($char === '-' || $char === '*' || $char === '+') {
            $ordered = false;
            $width = 1;
            $start = 1;
        } elseif ($char >= '0' && $char <= '9') {
            $digits = strspn($line, '0123456789', $indent);
            $delimiter = $line[$indent + $digits] ?? '';
            if ($digits > 9 || ($delimiter !== '.' && $delimiter !== ')')) {
                return null;
            }
            $ordered = true;
            $width = $digits + 1;
            $start = (int) substr($line, $indent, $digits);
            $char = $delimiter;
        } else {
            return null;
        }

        $after = $indent + $width;
        $rest = substr($line, $after);
        if ($rest !== '' && $rest[0] === "\t") {
            $rest = ' ' . substr($rest, 1);
        }
        if ($rest !== '' && $rest[0] !== ' ') {
            return null;
        }

        if (trim($rest) === '') {
            return ['ordered' => $ordered, 'char' => $char, 'start' => $start, 'contentIndent' => $after + 1, 'content' => '', 'empty' => true];
        }
        $spaces = strspn($rest, ' ');
        if ($spaces > 4) {
            return ['ordered' => $ordered, 'char' => $char, 'start' => $start, 'contentIndent' => $after + 1, 'content' => substr($rest, 1), 'empty' => false];
        }
        return ['ordered' => $ordered, 'char' => $char, 'start' => $start, 'contentIndent' => $after + $spaces, 'content' => substr($rest, $spaces), 'empty' => false];
    }

    /** Lines that end a lazy paragraph continuation or a table. */
    private static function startsBlock(string $line): bool
    {
        if (self::indent($line) > 3) {
            return false;
        }
        $trimmed = trim($line);
        return self::fenceOpen($line) !== null
            || self::heading($line) !== null
            || self::isRule($line)
            || self::isQuoteLine($line)
            || ($trimmed !== '' && $trimmed[0] === '[' && (self::openTag($trimmed) !== null || preg_match('~^\[/(quote|spoiler)\]$~i', $trimmed) === 1));
    }

    private static function isBlank(string $line): bool
    {
        return strspn($line, " \t") === strlen($line);
    }

    /** Expands tabs in leading whitespace to 4-column tab stops. */
    private static function expandLeadingTabs(string $line): string
    {
        $leading = strspn($line, " \t");
        if ($leading === 0 || !str_contains(substr($line, 0, $leading), "\t")) {
            return $line;
        }
        $column = 0;
        for ($k = 0; $k < $leading; $k++) {
            $column = $line[$k] === "\t" ? intdiv($column, 4) * 4 + 4 : $column + 1;
        }
        return str_repeat(' ', $column) . substr($line, $leading);
    }
}
