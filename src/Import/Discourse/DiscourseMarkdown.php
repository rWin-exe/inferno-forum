<?php

declare(strict_types=1);

namespace Inferno\Import\Discourse;

use Closure;
use Inferno\Formatter\Internal\Emoji;
use Inferno\Import\Markup\MarkdownSource;

/**
 * Discourse's Markdown (a post's "raw") as the board's. Most of it is the
 * same Markdown, with a line break wherever the author pressed Enter; what
 * differs:
 *
 *  - Quotes name who wrote them and where: [quote="jane, post:3, topic:45"]
 *    becomes [quote="Jane" post=…] with the post here.
 *  - Uploads are short addresses (![shot|690x388](upload://<base62>.png),
 *    [manual.pdf|attachment](upload://…) (12 KB)) or long ones below
 *    /uploads/<site>/original/; those the import brought over become
 *    [attach=…], the others link to where the files are.
 *  - [details="Summary"] (and <details><summary>) are spoilers here; inline
 *    [spoiler] is ||…||. [poll] blocks are the thread's poll, or a list of
 *    their options when the thread has another; [date=…] is the date as text.
 *  - Mentions name the member's username ("@jane"); they become the member's
 *    name here, and stay text ("\@team") when no member had it (groups).
 *  - BBCode ([b], [url=…], …) and the HTML Discourse allows (<b>, <br>,
 *    <a href>, <kbd>, …) are Markdown here, or their text where the board
 *    has no counterpart (colours, underlining).
 *
 * Code (fenced, indented, [code] and `spans`) is left as it is.
 */
final class DiscourseMarkdown
{
    /** Discourse's alphabet for short upload addresses (digits, then lower-case, then upper-case letters). */
    private const string BASE62 = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const string UPLOAD_LINK = '~(!?)\[((?:[^\[\]\n]|\[[^\[\]\n]*\])*)\]\(\s*<?(upload://[A-Za-z0-9]{1,27}(?:\.[A-Za-z0-9]{1,10})?|(?:https?:)?(?://[^\s/)>]+)?(?:/[^\s)>]*?)?/(?:uploads/short-url/[A-Za-z0-9]{1,27}(?:\.[A-Za-z0-9]{1,10})?|(?:original|optimized)/\dX/[^\s)>]+))>?(?:\s+"[^"\n]*")?\s*\)( ?\(\d+(?:[.,]\d+)? ?(?:[KMGT]?B|Bytes?)\))?~u';
    private const string MENTION = '/(?<=^|[\s(\[{<>"\'*_~!?,;])@([\p{L}\p{N}_][\p{L}\p{M}\p{N}_.\-]{0,59})/u';
    /** Block tags that must stand on lines of their own. */
    private const string BLOCK_TAGS = 'quote|details|poll|wrap|grid';

    /** @var array<string, true>|null sha1s of uploads found, while uploads() looks for them */
    private ?array $found = null;

    /**
     * @param Closure(int, int): ?array{id: int, username: string} $post a topic and a post's number there => that post here and its author's name
     * @param Closure(string): ?string $member a Discourse username, lower-cased => the member's name here
     * @param array<string, string> $emoji Discourse's own emoji that go by another name here: ":2024:" => ":emoji_2024:"
     */
    public function __construct(private readonly Closure $post, private readonly Closure $member, private readonly array $emoji = [])
    {
    }

    /**
     * The uploads the text shows, by their SHA-1 (as Discourse's uploads
     * table names them); not those in code.
     *
     * @return list<string>
     */
    public function uploads(string $raw): array
    {
        $this->found = [];
        try {
            $this->lines(self::split($raw), [], [], null);
            return array_map(strval(...), array_keys($this->found));
        } finally {
            $this->found = null;
        }
    }

    /**
     * @param array<string, int> $attachments upload SHA-1 => attachment here
     * @param array<string, string> $addresses upload SHA-1 => where the file is, for those not brought over
     * @param string|null $poll the name of the post's poll that is its thread's poll here (its block is left out)
     */
    public function convert(string $raw, array $attachments = [], array $addresses = [], ?string $poll = null): string
    {
        $out = $this->lines(self::split($raw), $attachments, $addresses, $poll);
        // Tags that went (wraps, a poll) may leave runs of blank lines.
        return trim(preg_replace("/\n{3,}/", "\n\n", rtrim(implode("\n", $out))) ?? '', "\n");
    }

    /**
     * The SHA-1 a short upload address stands for ("upload://r3AY…6.png", or just its name).
     */
    public static function sha1(string $short): ?string
    {
        $name = preg_replace('~^(?:upload://|.*/uploads/short-url/)~', '', $short) ?? '';
        $name = explode('.', $name, 2)[0];
        if ($name === '' || strlen($name) > 27 || strspn($name, self::BASE62) !== strlen($name)) {
            return null;
        }
        // Base 62 to base 256, digit by digit.
        $bytes = [0];
        foreach (str_split($name) as $char) {
            $carry = (int) strpos(self::BASE62, $char);
            foreach ($bytes as $i => $byte) {
                $value = $byte * 62 + $carry;
                $bytes[$i] = $value & 0xff;
                $carry = $value >> 8;
            }
            for (; $carry > 0; $carry >>= 8) {
                $bytes[] = $carry & 0xff;
            }
        }
        $hex = ltrim(bin2hex(implode('', array_map(chr(...), array_reverse($bytes)))), '0');
        return strlen($hex) <= 40 ? str_pad($hex, 40, '0', STR_PAD_LEFT) : null;
    }

    /**
     * @param list<string> $lines
     * @param array<string, int> $attachments
     * @param array<string, string> $addresses
     * @return list<string>
     */
    private function lines(array $lines, array $attachments, array $addresses, ?string $poll): array
    {
        $out = [];
        $fence = null;
        $bbcode = false;
        $dropping = false;
        $previous = '';
        $listed = false;
        $closed = false;
        $polled = false;
        foreach ($lines as $line) {
            if ($fence !== null) {
                $out[] = $line;
                if (MarkdownSource::endsFence($line, $fence)) {
                    $fence = null;
                }
                continue;
            }
            if ($bbcode) {
                // [code] … [/code]: a fenced block here.
                if (preg_match('~^\s*\[/code\]\s*$~i', $line) === 1) {
                    $out[] = '```';
                    $bbcode = false;
                } else {
                    $out[] = $line;
                }
                continue;
            }
            $fence = MarkdownSource::fence($line);
            if ($fence !== null) {
                $out[] = $line;
                continue;
            }
            // Indented code: after a blank line (or more of it), and not a list item's next paragraph.
            $indented = preg_match('/^(?: {4}|\t)/', $line) === 1;
            if ($indented && !$listed && (trim($previous) === '' || $previous === "\0code")) {
                $out[] = $line;
                $previous = "\0code";
                continue;
            }
            $trimmed = trim($line);
            if ($trimmed !== '' && !$indented) {
                $listed = preg_match('/^\s*(?:[-*+]|\d{1,9}[.)])\s/', $line) === 1;
            }
            $previous = $line;

            if ($dropping) {
                $dropping = preg_match('~^\[/poll\]$~i', $trimmed) !== 1;
                continue;
            }
            if (preg_match('~^\[code(?:=[^\]]*)?\]$~i', $trimmed) === 1) {
                $out[] = '```';
                $bbcode = true;
                continue;
            }
            $block = $this->block($trimmed, $poll);
            if ($block !== null) {
                $dropping = $block === "\0drop";
                if (preg_match('~^\[(/?)poll\b~i', $trimmed, $tag) === 1) {
                    // A poll kept as the list of its options: its title is a line of bold text, not a heading.
                    $polled = $tag[1] === '' && !$dropping;
                }
                if ($block === '' || $dropping) {
                    // A tag that goes (a poll, a wrap) still ends the block before it.
                    $out[] = '';
                    continue;
                }
                $closing = str_starts_with($block, '[/');
                // A quote or spoiler is a block of its own, apart from what comes before and after it.
                if ($out !== [] && trim($out[array_key_last($out)]) !== '' && (!$closing || $closed) && !str_ends_with(trim($out[array_key_last($out)]), ']')) {
                    $out[] = '';
                } elseif ($closed && !$closing) {
                    $out[] = '';
                }
                $out[] = $block;
                $closed = $closing;
                continue;
            }
            if ($closed && $trimmed !== '') {
                $out[] = '';
            }
            $closed = false;
            if ($polled && preg_match('/^#{1,6}\s+(.+?)(?:\s+#+)?$/', $trimmed, $title) === 1) {
                $line = '**' . $title[1] . '**';
            }
            $out[] = $this->inline($line, $attachments, $addresses);
        }
        if ($bbcode) {
            $out[] = '```';
        }
        return $out;
    }

    /**
     * A line that is a block tag, as the board writes it ("" to leave it
     * out, "\0drop" to leave out the poll it opens), or null for any other line.
     */
    private function block(string $line, ?string $poll): ?string
    {
        if ($line === '' || ($line[0] !== '[' && $line[0] !== '<')) {
            return null;
        }
        if (preg_match('~^\[quote(?:=("?)(.*?)\1)?\]$~i', $line, $m) === 1) {
            return $this->quote($m[2] ?? '');
        }
        if (preg_match('~^\[details(?:=("?)(.*?)\1)?(?:\s+open)?\]$~i', $line, $m) === 1 || preg_match('~^<details(?:\s[^>]*)?>\s*(?:<summary>(.*?)</summary>)?$~i', $line, $html) === 1) {
            return self::spoiler(html_entity_decode($m[2] ?? ($html[1] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        if (preg_match('~^<summary>(.*?)</summary>$~i', $line) === 1) {
            // A summary on a line of its own after <details>: the title is lost, the text is not.
            return '';
        }
        if (preg_match('~^(?:\[/(?:details|spoiler)\]|</details>)$~i', $line) === 1) {
            return '[/spoiler]';
        }
        if (preg_match('~^\[spoiler\]$~i', $line) === 1) {
            return '[spoiler]';
        }
        if (preg_match('~^\[poll(\s[^\]]*)?\]$~i', $line, $m) === 1) {
            $name = preg_match('/\bname=(?:"([^"]*)"|([^\s\]]+))/', $m[1] ?? '', $found) === 1 ? ($found[1] !== '' ? $found[1] : ($found[2] ?? '')) : 'poll';
            return $poll !== null && $name === $poll ? "\0drop" : '';
        }
        if (preg_match('~^\[/?(?:poll|wrap|grid|center|left|right|indent)(?:[=\s][^\]]*)?\]$~i', $line) === 1) {
            return '';
        }
        return preg_match('~^\[/quote\]$~i', $line) === 1 ? '[/quote]' : null;
    }

    /** [quote="jane, post:3, topic:45, full:true"] (or a display name and "username:jane") as the board writes it. */
    private function quote(string $attributes): string
    {
        $parts = array_map(trim(...), explode(',', html_entity_decode($attributes, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $name = array_shift($parts);
        $values = [];
        foreach ($parts as $part) {
            if (preg_match('/^([a-z_]+):\s*(.+)$/i', $part, $m) === 1) {
                $values[strtolower($m[1])] = trim($m[2]);
            }
        }
        $quoted = ctype_digit($values['topic'] ?? '') && ctype_digit($values['post'] ?? '') && $this->found === null
            ? ($this->post)((int) $values['topic'], (int) $values['post'])
            : null;
        $username = $values['username'] ?? $name;
        $shown = $quoted['username'] ?? ($this->found === null && $username !== '' ? ($this->member)(mb_strtolower($username)) : null) ?? $name;
        $shown = mb_substr(trim(str_replace(['"', ']', "\n"], '', $shown)), 0, 100);
        return '[quote' . ($shown !== '' ? '="' . $shown . '"' : '') . ($quoted !== null ? ' post=' . $quoted['id'] : '') . ']';
    }

    private static function spoiler(string $title): string
    {
        $title = mb_substr(trim(str_replace(['"', ']', "\n"], '', strip_tags($title))), 0, 100);
        return $title !== '' ? '[spoiler="' . $title . '"]' : '[spoiler]';
    }

    /**
     * A line's text outside `code`: first BBCode and HTML (which may write
     * code spans), then uploads, emoji and mentions.
     *
     * @param array<string, int> $attachments
     * @param array<string, string> $addresses
     */
    private function inline(string $line, array $attachments, array $addresses): string
    {
        $table = str_starts_with(ltrim($line), '|');
        $line = MarkdownSource::outsideCode($line, static fn (string $text): string => self::markup($text, $table));
        return MarkdownSource::outsideCode($line, fn (string $text): string => $this->text($text, $attachments, $addresses));
    }

    /**
     * @param array<string, int> $attachments
     * @param array<string, string> $addresses
     */
    private function text(string $text, array $attachments, array $addresses): string
    {
        $text = preg_replace_callback(self::UPLOAD_LINK, function (array $m) use ($attachments, $addresses): string {
            $sha1 = str_starts_with($m[3], 'upload://') || str_contains($m[3], '/uploads/short-url/')
                ? self::sha1($m[3])
                : (preg_match('~/(?:original|optimized)/\dX/(?:[0-9a-f]/)*([0-9a-f]{40})~i', $m[3], $long) === 1 ? strtolower($long[1]) : null);
            if ($sha1 === null) {
                return $m[0];
            }
            if ($this->found !== null) {
                $this->found[$sha1] = true;
                return $m[0];
            }
            if (isset($attachments[$sha1])) {
                return '[attach=' . $attachments[$sha1] . ']';
            }
            $label = preg_replace('/\|(?:attachment|video|audio|\d+x\d+(?:\s*,\s*\d+%)?)$/i', '', $m[2]) ?? $m[2];
            $address = $addresses[$sha1] ?? (str_starts_with($m[3], 'upload://') ? '' : $m[3]);
            if ($address === '') {
                // An upload Discourse no longer has: what it was called.
                return $label;
            }
            $address = str_starts_with($address, '//') ? 'https:' . $address : $address;
            return $m[1] === '!' ? '![' . $label . '](' . $address . ')' : '[' . $label . '](' . $address . ')' . ($m[4] ?? '');
        }, $text) ?? $text;
        if ($this->found !== null) {
            return $text;
        }
        // Image sizes Discourse keeps in the description: ![photo|690x388](…).
        $text = preg_replace('/(!\[[^\[\]\n|]*)\|\d+x\d+(?:\s*,\s*\d+%)?\]/', '$1]', $text) ?? $text;
        $text = $this->emoji($text);
        if (!str_contains($text, '@')) {
            return $text;
        }
        return preg_replace_callback(self::MENTION, function (array $m): string {
            $username = rtrim($m[1], '._-');
            $name = ($this->member)(mb_strtolower($username));
            $rest = substr($m[1], strlen($username));
            if ($name === null) {
                // A group, or a member who is gone: words, not a mention here.
                return '\\@' . $username . $rest;
            }
            return MarkdownSource::mention($name) . $rest;
        }, $text) ?? $text;
    }

    /** BBCode, the HTML Discourse allows in posts, inline spoilers and dates, as the board writes them. */
    private static function markup(string $text, bool $table): string
    {
        if (!str_contains($text, '[') && !str_contains($text, '<')) {
            return $text;
        }
        $pairs = [
            '~\[b\](.+?)\[/b\]~is' => '**$1**', '~\[i\](.+?)\[/i\]~is' => '*$1*', '~\[s\](.+?)\[/s\]~is' => '~~$1~~',
            '~\[spoiler\](.+?)\[/spoiler\]~is' => '||$1||', '~\[code\](.+?)\[/code\]~is' => '`$1`',
            '~\[url=([^\]\s]+)\](.+?)\[/url\]~is' => '[$2]($1)', '~\[url\]([^\[\s]+)\[/url\]~is' => '<$1>',
            '~\[img\]([^\[\s]+)\[/img\]~is' => '![]($1)', '~\[email\]([^\[\s]+)\[/email\]~is' => '$1',
            '~\[(u|color|size|font|left|right|center|sup|sub|highlight)(?:=[^\]]*)?\](.*?)\[/\1\]~is' => '$2',
        ];
        foreach ($pairs as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }
        $text = MarkdownSource::html($text, $table);
        return preg_replace_callback('~\[date(-range)?((?:\s+|=)[^\]\n]*)\]~i', static function (array $m): string {
            preg_match_all('/([a-z_]+)=(?:"([^"]*)"|([^\s\]]*))/i', ltrim($m[2]), $found, PREG_SET_ORDER);
            $values = [];
            foreach ($found as $value) {
                $values[strtolower($value[1])] = ($value[2] ?? '') !== '' ? $value[2] : ($value[3] ?? '');
            }
            if ($m[1] !== '' || isset($values['from'])) {
                $from = str_replace('T', ' ', $values['from'] ?? '');
                $to = str_replace('T', ' ', $values['to'] ?? '');
                $when = trim($from . ($to !== '' ? ' – ' . $to : ''));
            } else {
                preg_match('/^=?(\S+)/', ltrim($m[2]), $date);
                $when = trim(($date[1] ?? '') . ' ' . preg_replace('/:00$/', '', $values['time'] ?? ''));
            }
            $when = preg_replace('/(\d\d:\d\d):\d\d/', '$1', $when) ?? $when;
            $zone = $values['timezone'] ?? '';
            return $when !== '' ? $when . ($zone !== '' ? " ({$zone})" : '') : $m[0];
        }, $text) ?? $text;
    }

    /** Skin tones (":+1:t3:") left out, as the board's emoji have none; the community's own by their names here. */
    private function emoji(string $text): string
    {
        $text = !str_contains($text, ':t') ? $text : preg_replace('/(:[a-z0-9_+\-]{1,40}:)t[2-6]:/', '$1', $text) ?? $text;
        return $this->emoji === [] ? $text : strtr($text, $this->emoji);
    }

    /** Emoji by name (":+1:", ":slight_smile:") as the emoji themselves, for plain text such as a poll option's. */
    public static function emojiCharacters(string $text): string
    {
        if (!str_contains($text, ':')) {
            return $text;
        }
        return preg_replace_callback(
            '/:([a-z0-9_+\-]{1,40}):(?:t[2-6]:)?/',
            static fn (array $m): string => Emoji::MAP[$m[1]] ?? $m[0],
            $text,
        ) ?? $text;
    }

    /**
     * The lines of a post, each block tag on a line of its own:
     * "[quote=…]Hello" is "[quote=…]" and "Hello".
     *
     * @return list<string>
     */
    private static function split(string $raw): array
    {
        $lines = [];
        $fence = null;
        foreach (MarkdownSource::lines($raw) as $line) {
            if ($fence !== null) {
                $lines[] = $line;
                if (MarkdownSource::endsFence($line, $fence)) {
                    $fence = null;
                }
                continue;
            }
            $fence = MarkdownSource::fence($line);
            if ($fence !== null) {
                $lines[] = $line;
                continue;
            }
            // <details> with its <summary> on the next line: one tag, so the title stays.
            if ($lines !== [] && preg_match('~^\s*<summary>.*</summary>\s*$~i', $line) === 1 && preg_match('~^\s*<details(?:\s[^>]*)?>\s*$~i', $lines[array_key_last($lines)]) === 1) {
                $lines[array_key_last($lines)] = trim($lines[array_key_last($lines)]) . trim($line);
                continue;
            }
            foreach (self::tagLines($line) as $part) {
                $lines[] = $part;
            }
        }
        return $lines;
    }

    /** @return list<string> */
    private static function tagLines(string $line): array
    {
        $tags = self::BLOCK_TAGS;
        if (!str_contains($line, '[') || preg_match('/^(?: {4}|\t)/', $line) === 1) {
            return [$line];
        }
        // An opening tag that text follows.
        if (preg_match("~^(\\s{0,3})(\\[(?:{$tags})(?:=[^\\]\\n]*|\\s[^\\]\\n]*)?\\])(.+)$~i", $line, $m) === 1 && trim($m[3]) !== '') {
            return [$m[1] . $m[2], ...self::tagLines($m[3])];
        }
        // A closing tag after text, perhaps with more after it.
        if (preg_match("~^(.*?\\S)\\s*(\\[/(?:{$tags})\\])(.*)$~i", $line, $m) === 1) {
            return [$m[1], $m[2], ...(trim($m[3]) !== '' ? self::tagLines(ltrim($m[3])) : [])];
        }
        // A closing tag with text after it.
        if (preg_match("~^\\s*(\\[/(?:{$tags})\\])(.+)$~i", $line, $m) === 1 && trim($m[2]) !== '') {
            return [$m[1], ...self::tagLines(ltrim($m[2]))];
        }
        return [$line];
    }
}
