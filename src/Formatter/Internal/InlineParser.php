<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

/**
 * Inline Markdown+ parser.
 *
 * Follows the CommonMark inline algorithm (delimiter stack for emphasis with
 * the "openers bottom" optimisation, bracket stack for links/images) so the
 * work is linear in the input size. Backtick runs and bare-URL start
 * positions are pre-indexed once per call; every other scanner is bounded.
 * Nothing in the input is ever emitted as markup by this class: it only
 * builds an AST that the renderers escape.
 *
 * @internal
 */
final class InlineParser
{
    private const string SPECIAL = "\n\\`*_~|[]!@:<";
    private const int MAX_BRACKET_DEPTH = 32;
    private const int MAX_DELIMITER_RUN = 64;
    /** Emphasis delimiters per inline context; excess runs are literal text (bounds work and nesting). */
    private const int MAX_DELIMITERS = 1000;
    private const int MAX_DESTINATION_LENGTH = 2048;
    private const int MAX_TITLE_LENGTH = 512;
    private const int MAX_PAREN_DEPTH = 32;
    private const int MAX_MENTION_LENGTH = 50;
    /** Emoji of the board's own in one message; further ones stay text (each is a picture for the reader). */
    private const int MAX_OWN_EMOJI = 200;

    private string $s = '';
    private int $pos = 0;
    private int $len = 0;
    private Node $container;
    private ?Delimiter $delimiters = null;
    private ?Bracket $brackets = null;
    private int $delimiterCount = 0;

    /** @var array<int, list<int>> run length => start offsets (ascending) */
    private array $backtickRuns = [];
    /** @var array<int, int> run length => cursor into $backtickRuns */
    private array $backtickCursor = [];
    /** @var list<int> */
    private array $urlStarts = [];
    private int $urlCursor = 0;
    /** Where the last emoji ended: the next may follow at once (":a::b:"). */
    private int $emojiEnd = -1;
    private int $ownEmoji = 0;

    /** @var array<string, string> mb_strtolower(name) => name as written */
    public array $mentionNames = [];

    public function __construct()
    {
        $this->container = new Node(NodeType::Paragraph);
    }

    public function parse(string $text, Node $container): void
    {
        $this->s = $text;
        $this->len = strlen($text);
        $this->pos = 0;
        $this->container = $container;
        $this->delimiters = null;
        $this->brackets = null;
        $this->delimiterCount = 0;
        $this->emojiEnd = -1;
        $this->indexBackticks();
        $this->indexUrls();

        while ($this->pos < $this->len) {
            if ($this->atUrlStart() && $this->bareUrl()) {
                continue;
            }

            $char = $this->s[$this->pos];
            match ($char) {
                "\n" => $this->lineBreak(),
                '\\' => $this->backslash(),
                '`' => $this->backticks(),
                '*', '_', '~', '|' => $this->delimiterRun($char),
                '[' => $this->openBracket(false),
                '!' => ($this->s[$this->pos + 1] ?? '') === '[' ? $this->openBracket(true) : $this->literal('!'),
                ']' => $this->closeBracket(),
                '@' => $this->mention(),
                ':' => $this->emoji(),
                '<' => $this->angleAutolink(),
                default => $this->textRun(),
            };
        }

        $this->processEmphasis(null);
        $this->brackets = null;
    }

    // ---------------------------------------------------------------------
    // Scanners
    // ---------------------------------------------------------------------

    private function textRun(): void
    {
        $end = $this->pos + strcspn($this->s, self::SPECIAL, $this->pos);
        $nextUrl = $this->urlStarts[$this->urlCursor] ?? PHP_INT_MAX;
        if ($nextUrl > $this->pos && $nextUrl < $end) {
            $end = $nextUrl;
        }
        if ($end <= $this->pos) {
            $end = $this->pos + 1;
        }
        $this->appendText(substr($this->s, $this->pos, $end - $this->pos));
        $this->pos = $end;
    }

    private function literal(string $text): void
    {
        $this->appendText($text);
        $this->pos += strlen($text);
    }

    private function lineBreak(): void
    {
        $this->container->appendChild(new Node(NodeType::LineBreak));
        $this->pos++;
    }

    private function backslash(): void
    {
        $next = $this->s[$this->pos + 1] ?? '';
        if ($next === "\n") {
            $this->container->appendChild(new Node(NodeType::LineBreak));
            $this->pos += 2;
        } elseif ($next !== '' && str_contains(Chars::ASCII_PUNCTUATION, $next)) {
            $this->appendText($next);
            $this->pos += 2;
        } else {
            $this->literal('\\');
        }
    }

    private function backticks(): void
    {
        $count = strspn($this->s, '`', $this->pos);
        $after = $this->pos + $count;
        $closer = $this->findBacktickCloser($count, $after);
        if ($closer === null) {
            $this->appendText(str_repeat('`', $count));
            $this->pos = $after;
            return;
        }

        $content = str_replace("\n", ' ', substr($this->s, $after, $closer - $after));
        if (strlen($content) >= 2 && $content[0] === ' ' && $content[-1] === ' ' && trim($content, ' ') !== '') {
            $content = substr($content, 1, -1);
        }
        $this->container->appendChild(new Node(NodeType::Code, $content));
        $this->pos = $closer + $count;
    }

    private function delimiterRun(string $char): void
    {
        $start = $this->pos;
        $count = strspn($this->s, $char, $start);
        $this->pos += $count;

        $isPair = $char === '~' || $char === '|';
        if (($isPair && $count !== 2) || $count > self::MAX_DELIMITER_RUN || $this->delimiterCount >= self::MAX_DELIMITERS) {
            $this->appendText(str_repeat($char, $count));
            return;
        }

        $before = Chars::before($this->s, $start);
        $after = Chars::at($this->s, $this->pos);
        $beforeSpace = Chars::isWhitespace($before);
        $afterSpace = Chars::isWhitespace($after);
        $beforePunct = Chars::isPunctuation($before);
        $afterPunct = Chars::isPunctuation($after);

        $leftFlanking = !$afterSpace && (!$afterPunct || $beforeSpace || $beforePunct);
        $rightFlanking = !$beforeSpace && (!$beforePunct || $afterSpace || $afterPunct);

        if ($char === '_') {
            // Intraword underscores never emphasise: snake_case_words stay intact.
            $canOpen = $leftFlanking && (!$rightFlanking || $beforePunct);
            $canClose = $rightFlanking && (!$leftFlanking || $afterPunct);
        } else {
            $canOpen = $leftFlanking;
            $canClose = $rightFlanking;
        }

        if (!$canOpen && !$canClose) {
            $this->appendText(str_repeat($char, $count));
            return;
        }

        $node = $this->appendMarker(str_repeat($char, $count));
        $this->delimiterCount++;
        $delimiter = new Delimiter($node, $char, $count, $count, $canOpen, $canClose);
        $delimiter->previous = $this->delimiters;
        if ($this->delimiters !== null) {
            $this->delimiters->next = $delimiter;
        }
        $this->delimiters = $delimiter;
    }

    private function openBracket(bool $image): void
    {
        if (!$image && $this->attachment()) {
            return;
        }

        $text = $image ? '![' : '[';
        $depth = ($this->brackets->depth ?? 0) + 1;
        if ($depth > self::MAX_BRACKET_DEPTH) {
            $this->literal($text);
            return;
        }

        $node = $this->appendMarker($text);
        $this->brackets = new Bracket($node, $image, $this->delimiters, $this->brackets, $depth);
        $this->pos += strlen($text);
    }

    private function closeBracket(): void
    {
        $this->pos++;
        $opener = $this->brackets;
        if ($opener === null) {
            $this->appendText(']');
            return;
        }
        if (!$opener->active) {
            $this->brackets = $opener->previous;
            $this->appendText(']');
            return;
        }

        $tail = $this->linkTail($this->pos);
        if ($tail === null) {
            $this->brackets = $opener->previous;
            $this->appendText(']');
            return;
        }

        [$destination, $title, $end] = $tail;
        $this->pos = $end;

        $link = new Node($opener->image ? NodeType::Image : NodeType::Link, '', ['dest' => $destination, 'title' => $title]);
        for ($node = $opener->node->next; $node !== null; $node = $next) {
            $next = $node->next;
            $link->appendChild($node);
        }
        $this->container->appendChild($link);
        $this->processEmphasis($opener->previousDelimiter);

        $this->brackets = $opener->previous;
        $opener->node->unlink();

        if (!$opener->image) {
            // No links inside links: earlier "[" openers can no longer form links.
            for ($bracket = $this->brackets; $bracket !== null; $bracket = $bracket->previous) {
                if (!$bracket->image) {
                    $bracket->active = false;
                }
            }
            $this->unwrapNestedLinks($link);
        }
    }

    /**
     * Parses "(destination "title")" after a closing bracket.
     *
     * @return array{0: string, 1: ?string, 2: int}|null destination, title, offset after ")"
     */
    private function linkTail(int $p): ?array
    {
        if (($this->s[$p] ?? '') !== '(') {
            return null;
        }
        $p = $this->skipSpace($p + 1);

        if (($this->s[$p] ?? '') === '<') {
            $length = strcspn($this->s, ">\n<", $p + 1, self::MAX_DESTINATION_LENGTH);
            if (($this->s[$p + 1 + $length] ?? '') !== '>') {
                return null;
            }
            $destination = substr($this->s, $p + 1, $length);
            $p += $length + 2;
        } else {
            $start = $p;
            $depth = 0;
            while ($p < $this->len) {
                if ($p - $start > self::MAX_DESTINATION_LENGTH) {
                    return null;
                }
                $c = $this->s[$p];
                if ($c === '\\' && $p + 1 < $this->len && str_contains(Chars::ASCII_PUNCTUATION, $this->s[$p + 1])) {
                    $p += 2;
                    continue;
                }
                if ($c === '(') {
                    if (++$depth > self::MAX_PAREN_DEPTH) {
                        return null;
                    }
                } elseif ($c === ')') {
                    if ($depth === 0) {
                        break;
                    }
                    $depth--;
                } elseif (ord($c) <= 0x20) {
                    break;
                }
                $p++;
            }
            if ($depth !== 0) {
                return null;
            }
            $destination = substr($this->s, $start, $p - $start);
        }

        $beforeTitle = $p;
        $p = $this->skipSpace($p);
        $title = null;
        $open = $this->s[$p] ?? '';
        if ($p > $beforeTitle && ($open === '"' || $open === "'" || $open === '(')) {
            $close = $open === '(' ? ')' : $open;
            $q = $p + 1;
            while ($q < $this->len && $q - $p <= self::MAX_TITLE_LENGTH) {
                $c = $this->s[$q];
                if ($c === '\\' && $q + 1 < $this->len) {
                    $q += 2;
                    continue;
                }
                if ($c === $close || ($open === '(' && $c === '(')) {
                    break;
                }
                $q++;
            }
            if (($this->s[$q] ?? '') !== $close) {
                return null;
            }
            $title = UrlPolicy::decode(substr($this->s, $p + 1, $q - $p - 1));
            $p = $this->skipSpace($q + 1);
        }

        if (($this->s[$p] ?? '') !== ')') {
            return null;
        }
        return [$destination, $title, $p + 1];
    }

    /** Spaces and tabs, plus at most one line ending. */
    private function skipSpace(int $p): int
    {
        $p += strspn($this->s, " \t", $p);
        if (($this->s[$p] ?? '') === "\n") {
            $p++;
            $p += strspn($this->s, " \t", $p);
        }
        return $p;
    }

    /** "[attach=123]" */
    private function attachment(): bool
    {
        // PCRE scans ahead for a pattern's required closing character, which would make
        // every "[" cost O(remaining text) — quadratic on "[[[[…". Check the literal
        // prefix first and match within a window no longer than the longest match.
        if (substr_compare($this->s, '[attach=', $this->pos, 8, true) !== 0
            || preg_match('/^\[attach=(\d{1,10})\]/i', substr($this->s, $this->pos, 20), $m) !== 1) {
            return false;
        }
        $this->container->appendChild(new Node(NodeType::Attachment, $m[0], ['id' => (int) $m[1]]));
        $this->pos += strlen($m[0]);
        return true;
    }

    /** "@Name" or '@"Name With Spaces"'; e-mail addresses are left alone. */
    private function mention(): void
    {
        $before = Chars::before($this->s, $this->pos);
        $boundary = $before === '' || Chars::isWhitespace($before)
            || (Chars::isPunctuation($before) && !str_contains('@./\\:=+-_&%#$', $before));
        if (!$boundary) {
            $this->literal('@');
            return;
        }

        $name = null;
        $raw = '';
        if (($this->s[$this->pos + 1] ?? '') === '"') {
            $length = strcspn($this->s, "\"\n", $this->pos + 2, self::MAX_MENTION_LENGTH * 4 + 1);
            if (($this->s[$this->pos + 2 + $length] ?? '') === '"') {
                $candidate = trim(substr($this->s, $this->pos + 2, $length));
                if ($candidate !== '' && mb_strlen($candidate) <= self::MAX_MENTION_LENGTH) {
                    $name = $candidate;
                    $raw = substr($this->s, $this->pos, $length + 3);
                }
            }
        } elseif (preg_match('/\G[\p{L}\p{M}\p{N}_.\-]{1,50}/u', $this->s, $m, 0, $this->pos + 1) === 1) {
            $candidate = rtrim($m[0], '._-');
            if ($candidate !== '' && preg_match('/^[\p{L}\p{N}]/u', $candidate) === 1) {
                $name = $candidate;
                $raw = '@' . $candidate;
            }
        }

        if ($name === null) {
            $this->literal('@');
            return;
        }

        $this->mentionNames[mb_strtolower($name)] ??= $name;
        $this->container->appendChild(new Node(NodeType::Mention, $raw, ['name' => $name]));
        $this->pos += strlen($raw);
    }

    /**
     * ":fire:" is the character; any other name may be one of the board's own
     * emoji, which are looked up when the message is shown (MessageHtml).
     */
    private function emoji(): void
    {
        if (preg_match('/^:([a-z0-9_+\-]{1,32}):/', substr($this->s, $this->pos, 34), $m) === 1) {
            if (isset(Emoji::MAP[$m[1]])) {
                $this->appendText(Emoji::MAP[$m[1]]);
            } elseif (strlen($m[1]) > 1 && $this->ownEmoji < self::MAX_OWN_EMOJI && preg_match('/[a-z]/', $m[1]) === 1
                && ($this->pos === $this->emojiEnd || preg_match('/^[\p{L}\p{N}:]$/u', Chars::before($this->s, $this->pos)) !== 1)) {
                // Not in times ("12:30:45") or names ("std::string::size").
                $this->container->appendChild(new Node(NodeType::Emoji, $m[1]));
                $this->ownEmoji++;
            } else {
                $this->literal(':');
                return;
            }
            $this->pos += strlen($m[0]);
            $this->emojiEnd = $this->pos;
            return;
        }
        $this->literal(':');
    }

    /** "<https://example.com>" */
    private function angleAutolink(): void
    {
        // Bounded like attachment(): a cheap first-character check, then a window.
        if (stripos('hm', $this->s[$this->pos + 1] ?? ' ') !== false
            && preg_match('/^<((?:https?|mailto):[^\s<>]{1,2048})>/i', substr($this->s, $this->pos, 2060), $m) === 1) {
            $link = new Node(NodeType::Link, '', ['dest' => $m[1], 'title' => null, 'autolink' => true]);
            $link->appendChild(new Node(NodeType::Text, $m[1]));
            $this->container->appendChild($link);
            $this->pos += strlen($m[0]);
            return;
        }
        $this->literal('<');
    }

    /** Bare "https://…" / "www.…" URLs (GFM autolink extension rules). */
    private function bareUrl(): bool
    {
        // Inside potential link text ("[see https://x](…)") the URL must stop at "]".
        $pattern = $this->brackets !== null ? '/\G(?:https?:\/\/|www\.)[^\s<>"`\]]*/i' : '/\G(?:https?:\/\/|www\.)[^\s<>"`]*/i';
        if (preg_match($pattern, $this->s, $m, 0, $this->pos) !== 1) {
            return false;
        }
        $candidate = $m[0];

        // Trailing punctuation is not part of the URL; nor is an unbalanced ")" or "]".
        $open = substr_count($candidate, '(');
        $close = substr_count($candidate, ')');
        $openSquare = substr_count($candidate, '[');
        $closeSquare = substr_count($candidate, ']');
        $end = strlen($candidate);
        while ($end > 0) {
            $c = $candidate[$end - 1];
            if (str_contains("?!.,:*_~';", $c)) {
                $end--;
            } elseif ($c === ')' && $close > $open) {
                $close--;
                $end--;
            } elseif ($c === ']' && $closeSquare > $openSquare) {
                $closeSquare--;
                $end--;
            } else {
                break;
            }
        }
        $candidate = substr($candidate, 0, $end);

        $isWww = strncasecmp($candidate, 'www.', 4) === 0;
        $prefix = $isWww ? 4 : (int) strpos($candidate, '//') + 2;
        if (strlen($candidate) <= $prefix) {
            return false;
        }

        $link = new Node(NodeType::Link, '', [
            'dest' => $isWww ? 'http://' . $candidate : $candidate,
            'title' => null,
            'autolink' => true,
            'bare' => true,
        ]);
        $link->appendChild(new Node(NodeType::Text, $candidate));
        $this->container->appendChild($link);
        $this->pos += strlen($candidate);
        return true;
    }

    // ---------------------------------------------------------------------
    // Emphasis resolution (CommonMark "process emphasis")
    // ---------------------------------------------------------------------

    private function processEmphasis(?Delimiter $stackBottom): void
    {
        /** @var array<string, ?Delimiter> $openersBottom */
        $openersBottom = [];

        $closer = $this->delimiters;
        while ($closer !== null && $closer->previous !== $stackBottom) {
            $closer = $closer->previous;
        }

        while ($closer !== null) {
            if (!$closer->canClose) {
                $closer = $closer->next;
                continue;
            }

            $key = $closer->char . ($closer->canOpen ? '1' : '0') . ($closer->originalCount % 3);
            $bottom = array_key_exists($key, $openersBottom) ? $openersBottom[$key] : $stackBottom;
            $isPair = $closer->char === '~' || $closer->char === '|';

            $opener = $closer->previous;
            $found = false;
            while ($opener !== null && $opener !== $stackBottom && $opener !== $bottom) {
                if ($opener->char === $closer->char && $opener->canOpen) {
                    $oddMatch = !$isPair
                        && ($closer->canOpen || $opener->canClose)
                        && $closer->originalCount % 3 !== 0
                        && ($opener->originalCount + $closer->originalCount) % 3 === 0;
                    if (!$oddMatch) {
                        $found = true;
                        break;
                    }
                }
                $opener = $opener->previous;
            }

            $oldCloser = $closer;
            if ($found) {
                $use = $isPair ? 2 : ($closer->count >= 2 && $opener->count >= 2 ? 2 : 1);
                $type = match ($closer->char) {
                    '~' => NodeType::Strike,
                    '|' => NodeType::InlineSpoiler,
                    default => $use === 2 ? NodeType::Strong : NodeType::Emphasis,
                };

                $opener->count -= $use;
                $closer->count -= $use;
                $openerNode = $opener->node;
                $closerNode = $closer->node;
                $openerNode->literal = str_repeat($opener->char, $opener->count);
                $closerNode->literal = str_repeat($closer->char, $closer->count);

                $wrapper = new Node($type);
                for ($node = $openerNode->next; $node !== null && $node !== $closerNode; $node = $next) {
                    $next = $node->next;
                    $wrapper->appendChild($node);
                }
                $openerNode->insertAfter($wrapper);

                for ($between = $closer->previous; $between !== null && $between !== $opener; $between = $previous) {
                    $previous = $between->previous;
                    $this->removeDelimiter($between);
                }
                if ($opener->count === 0) {
                    $openerNode->unlink();
                    $this->removeDelimiter($opener);
                }
                if ($closer->count === 0) {
                    $closerNode->unlink();
                    $next = $closer->next;
                    $this->removeDelimiter($closer);
                    $closer = $next;
                }
            } else {
                $closer = $closer->next;
                $openersBottom[$key] = $oldCloser->previous;
                if (!$oldCloser->canOpen) {
                    $this->removeDelimiter($oldCloser);
                }
            }
        }

        while ($this->delimiters !== null && $this->delimiters !== $stackBottom) {
            $this->removeDelimiter($this->delimiters);
        }
    }

    private function removeDelimiter(Delimiter $delimiter): void
    {
        if ($delimiter->previous !== null) {
            $delimiter->previous->next = $delimiter->next;
        }
        if ($delimiter->next !== null) {
            $delimiter->next->previous = $delimiter->previous;
        } else {
            $this->delimiters = $delimiter->previous;
        }
        $delimiter->previous = null;
        $delimiter->next = null;
    }

    /**
     * Links cannot contain links: autolinks, mentions and attachments
     * inside link text are turned back into plain text.
     */
    private function unwrapNestedLinks(Node $parent): void
    {
        $child = $parent->firstChild;
        while ($child !== null) {
            $next = $child->next;
            switch ($child->type) {
                case NodeType::Link:
                    $first = $child->firstChild;
                    for ($inner = $child->firstChild; $inner !== null; $inner = $following) {
                        $following = $inner->next;
                        $child->insertBefore($inner);
                    }
                    $child->unlink();
                    $next = $first ?? $next;
                    break;
                case NodeType::Mention:
                case NodeType::Attachment:
                    $child->insertBefore(new Node(NodeType::Text, $child->literal));
                    $child->unlink();
                    break;
                default:
                    if ($child->firstChild !== null) {
                        $this->unwrapNestedLinks($child);
                    }
            }
            $child = $next;
        }
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function appendText(string $text): void
    {
        if ($text === '') {
            return;
        }
        $last = $this->container->lastChild;
        if ($last !== null && $last->type === NodeType::Text && !$last->marker) {
            $last->literal .= $text;
            return;
        }
        $this->container->appendChild(new Node(NodeType::Text, $text));
    }

    private function appendMarker(string $text): Node
    {
        $node = new Node(NodeType::Text, $text);
        $node->marker = true;
        $this->container->appendChild($node);
        return $node;
    }

    private function indexBackticks(): void
    {
        $this->backtickRuns = [];
        $this->backtickCursor = [];
        if (!str_contains($this->s, '`')) {
            return;
        }
        preg_match_all('/`+/', $this->s, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $offset]) {
            $this->backtickRuns[strlen($run)][] = $offset;
        }
    }

    /**
     * Next maximal backtick run of exactly $length starting at or after
     * $from. Scanning is strictly forward, so cursors only ever advance:
     * amortised O(1) per lookup and no quadratic behaviour on unmatched runs.
     */
    private function findBacktickCloser(int $length, int $from): ?int
    {
        $runs = $this->backtickRuns[$length] ?? null;
        if ($runs === null) {
            return null;
        }
        $cursor = $this->backtickCursor[$length] ?? 0;
        $count = count($runs);
        while ($cursor < $count && $runs[$cursor] < $from) {
            $cursor++;
        }
        $this->backtickCursor[$length] = $cursor;
        return $runs[$cursor] ?? null;
    }

    private function indexUrls(): void
    {
        $this->urlStarts = [];
        $this->urlCursor = 0;
        if (stripos($this->s, 'http') === false && stripos($this->s, 'www.') === false) {
            return;
        }
        if (preg_match_all('/(?<![\p{L}\p{N}_\/@.\-])(?:https?:\/\/|www\.)/iu', $this->s, $matches, PREG_OFFSET_CAPTURE) > 0) {
            $this->urlStarts = array_column($matches[0], 1);
        }
    }

    private function atUrlStart(): bool
    {
        while (isset($this->urlStarts[$this->urlCursor]) && $this->urlStarts[$this->urlCursor] < $this->pos) {
            $this->urlCursor++;
        }
        return ($this->urlStarts[$this->urlCursor] ?? -1) === $this->pos;
    }
}
