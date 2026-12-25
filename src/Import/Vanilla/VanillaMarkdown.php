<?php

declare(strict_types=1);

namespace Inferno\Import\Vanilla;

use Closure;
use Inferno\Import\Markup\MarkdownSource;

/**
 * Vanilla's Markdown as the board's. Most of it is the same Markdown, with a
 * line break wherever the author pressed Enter; what differs:
 *
 *  - A quote starts with a line that names the author, in the forum's
 *    language ("> @Jane Doe said:"), sometimes with a link to the comment.
 *    It becomes [quote="Jane Doe" post=…].
 *  - Lines that begin with ">!" are a spoiler.
 *  - Files are links below /uploads/; those the import brought over become
 *    [attach=…].
 *  - HTML may stand in it, and &entities; both are Markdown here, or text.
 *
 * Code (fenced, indented and `spans`) is left as it is.
 */
final class VanillaMarkdown
{
    private const string LINK = '~(!?)\[((?:[^\[\]\n]|\[[^\[\]\n]*\])*)\]\(\s*<?([^\s<>)]+)>?(?:\s+"[^"\n]*")?\s*\)~u';
    /** HTML that is a block of its own: Markdown leaves alone what is in it. */
    private const string HTML_BLOCK = '~^ {0,3}<(blockquote|div|p|ul|ol|table|pre|details|h[1-6]|dl|figure|iframe|object|video|audio|center)(?=[\s>/])~i';

    /** @var array<string, true>|null files found, while files() looks for them */
    private ?array $found = null;

    /**
     * @param Closure(string): ?string $member a member's name in Vanilla => their name here
     * @param Closure(string): ?int $post what a quote is of ("comment:12", "discussion:3") => the post here
     * @param Closure(string, array<string, int>): string $html HTML and the files there are => the board's Markdown
     * @param Closure(string): list<string> $filesInHtml the files HTML shows
     */
    public function __construct(
        private readonly Closure $member,
        private readonly Closure $post,
        private readonly Closure $html,
        private readonly Closure $filesInHtml,
    ) {
    }

    /**
     * The files the text shows, as VanillaMarkup::file() names them; not those in code.
     *
     * @return list<string>
     */
    public function files(string $markdown): array
    {
        $this->found = [];
        try {
            $this->blocks(MarkdownSource::lines($markdown), [], 0);
            return array_keys($this->found);
        } finally {
            $this->found = null;
        }
    }

    /**
     * @param array<string, int> $files a file as files() names it => attachment here
     */
    public function convert(string $markdown, array $files = []): string
    {
        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $this->blocks(self::split($markdown), $files, 0))) ?? '', "\n");
    }

    /**
     * The lines of a text. Quotes and spoilers in BBCode, which Vanilla read
     * in every format, begin and end on lines of their own here; a spoiler
     * within a line is one there.
     *
     * @return list<string>
     */
    private static function split(string $markdown): array
    {
        $lines = [];
        $fence = null;
        foreach (MarkdownSource::lines($markdown) as $line) {
            $within = $fence !== null;
            $fence = $within ? (MarkdownSource::endsFence($line, $fence) ? null : $fence) : MarkdownSource::fence($line);
            if ($within || $fence !== null || !str_contains($line, '[')) {
                $lines[] = $line;
                continue;
            }
            $line = MarkdownSource::outsideCode($line, static fn (string $text): string => preg_replace(
                [
                    '~(\S[ \t]*)\[spoiler\](.+?)\[/spoiler\]~i',
                    '~\[spoiler\](.+?)\[/spoiler\](?=[ \t]*\S)~i',
                    '~\[(quote|spoiler)((?:=|\s)[^\]]*)?\][ \t]*(?=\S)~i',
                    '~(?<=\S)[ \t]*\[/(quote|spoiler)\]~i',
                    '~\[/(quote|spoiler)\][ \t]*(?=\S)~i',
                ],
                ['$1||$2||', '||$1||', "[$1$2]\n", "\n[/$1]", "[/$1]\n"],
                $text,
            ) ?? $text);
            array_push($lines, ...explode("\n", $line));
        }
        return $lines;
    }

    /**
     * @param list<string> $lines
     * @param array<string, int> $files
     * @return list<string>
     */
    private function blocks(array $lines, array $files, int $depth): array
    {
        $out = [];
        $fence = null;
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            if ($fence !== null) {
                $out[] = $line;
                if (MarkdownSource::endsFence($line, $fence)) {
                    $fence = null;
                }
                continue;
            }
            $fence = MarkdownSource::fence($line);
            // Code by its indent begins after a blank line; within a list it is the item's next lines.
            $before = $lines[$i - 1] ?? '';
            if ($fence !== null || (preg_match('/^(?: {4}|\t)/', $line) === 1 && (trim($before) === '' || preg_match('/^(?: {4}|\t)/', $before) === 1))) {
                $out[] = $line;
                continue;
            }
            if (preg_match(self::HTML_BLOCK, $line, $m) === 1) {
                $end = self::endOfElement($lines, $i, strtolower($m[1]));
                $html = implode("\n", array_slice($lines, $i, $end - $i + 1));
                if ($this->found !== null) {
                    $this->found += array_fill_keys(($this->filesInHtml)($html), true);
                } else {
                    array_push($out, '', ...explode("\n", ($this->html)($html, $files)));
                    $out[] = '';
                }
                $i = $end;
                continue;
            }
            $kind = self::quoted($line);
            if ($kind !== '' && $depth < 20) {
                $body = [];
                while ($i < $count && self::quoted($lines[$i]) === $kind) {
                    $body[] = preg_replace($kind === '!' ? '/^ {0,3}>! ?/' : '/^ {0,3}> ?/', '', $lines[$i], 1) ?? $lines[$i];
                    $i++;
                }
                $i--;
                array_push($out, ...$this->quote($kind, $body, $files, $depth));
                continue;
            }
            $out[] = $this->tag($line) ?? $this->inline($line, $files);
        }
        return $out;
    }

    /** What a quoted line is of: "!" for a spoiler, ">" for a quote, "" for neither. */
    private static function quoted(string $line): string
    {
        return preg_match('/^ {0,3}>(!?)/', $line, $m) === 1 ? ($m[1] === '!' ? '!' : '>') : '';
    }

    /**
     * @param list<string> $body
     * @param array<string, int> $files
     * @return list<string>
     */
    private function quote(string $kind, array $body, array $files, int $depth): array
    {
        $header = $kind === '!' ? '[spoiler]' : $this->header($body[0] ?? '');
        if ($header === null) {
            // A quote that does not say whose it is stays as it is.
            return array_map(static fn (string $line): string => rtrim('> ' . $line), $this->blocks($body, $files, $depth + 1));
        }
        if ($kind !== '!') {
            array_shift($body);
        }
        $said = explode("\n", trim(implode("\n", $this->blocks($body, $files, $depth + 1)), "\n"));
        return ['', $header, ...$said, $kind === '!' ? '[/spoiler]' : '[/quote]', ''];
    }

    /**
     * The opening tag of a quote whose first line names its author: that ends
     * with a colon, and says so in a word or two after the name.
     */
    private function header(string $line): ?string
    {
        $line = trim($line);
        $origin = preg_match('~/discussion/(?:(comment)/)?(\d{1,18})~', $line, $m) === 1 ? ($m[1] !== '' ? 'comment:' : 'discussion:') . $m[2] : '';
        // Links as their text, without the arrow that leads to the comment.
        $line = trim(preg_replace(['~\[([^\[\]]*)\]\([^)\s]*\)~', '/[*_]{1,3}/', '/[»›→\s]+$/u'], ['$1', '', ''], $line) ?? $line);
        if (mb_strlen($line) > 120 || preg_match('/^(@?)("?)(.+?)\2?((?:\s+\p{L}+){0,3})\s?[:：]$/u', $line, $m) !== 1) {
            return null;
        }
        [$mentioned, $words] = [$m[1] === '@', explode(' ', trim(str_replace('"', '', $m[3] . $m[4])))];
        $name = null;
        // "Max Mustermann hat geschrieben": the longest beginning that is a member's name.
        for ($length = count($words); $length > 0 && $name === null; $length--) {
            $name = ($this->member)(implode(' ', array_slice($words, 0, $length)));
        }
        if ($name === null && !$mentioned && $origin === '') {
            return null;
        }
        $name = str_replace(['"', ']', '['], '', $name ?? ($m[2] === '"' ? $m[3] : $words[0]));
        $post = $origin !== '' ? ($this->post)($origin) : null;
        return '[quote="' . mb_substr($name, 0, 100) . '"' . ($post !== null ? ' post=' . $post : '') . ']';
    }

    /** A line that opens or closes a quote or spoiler in BBCode, as the board writes it. */
    private function tag(string $line): ?string
    {
        if (preg_match('~^\s*\[(?:/(?:quote|spoiler)|spoiler(?:=[^\]]*)?)\]\s*$~i', $line) === 1) {
            return strtolower(substr(trim($line), 0, 8)) . substr(trim($line), 8);
        }
        if (preg_match('~^\s*\[quote(?:\s+author)?(?:=("?)(.*?)\1)?\]\s*$~i', $line, $m) !== 1) {
            return null;
        }
        [$author, $origin] = VanillaMarkup::origin($m[2] ?? '');
        $author = str_replace(['"', ']', '['], '', ($this->member)($author) ?? $author);
        $post = $origin !== '' ? ($this->post)($origin) : null;
        return '[quote' . ($author !== '' ? '="' . $author . '"' : '') . ($post !== null ? ' post=' . $post : '') . ']';
    }

    /**
     * The line on which an element ends that begins on line $from; the last line when it never does.
     *
     * @param list<string> $lines
     */
    private static function endOfElement(array $lines, int $from, string $tag): int
    {
        $open = 0;
        $count = count($lines);
        for ($i = $from; $i < $count; $i++) {
            $open += preg_match_all("~<{$tag}(?=[\\s>/])~i", $lines[$i]) - preg_match_all("~</{$tag}\\s*>~i", $lines[$i]);
            if ($open <= 0) {
                return $i;
            }
        }
        return $count - 1;
    }

    /**
     * @param array<string, int> $files
     */
    private function inline(string $line, array $files): string
    {
        if (strpbrk($line, '<&@[') === false) {
            return $line;
        }
        $table = str_starts_with(ltrim($line), '|');
        $line = MarkdownSource::outsideCode($line, static fn (string $text): string => MarkdownSource::html($text, $table));
        return MarkdownSource::outsideCode($line, function (string $text) use ($files): string {
            $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = preg_replace_callback(self::LINK, function (array $m) use ($files): string {
                $file = VanillaMarkup::file($m[3]);
                if ($file !== null && $this->found !== null) {
                    $this->found[$file] = true;
                }
                return $file !== null && isset($files[$file]) ? '[attach=' . $files[$file] . ']' : $m[0];
            }, $text) ?? $text;
            return VanillaMarkup::withMentions($text, fn (string $name): ?string => $this->mentioned($name));
        });
    }

    private function mentioned(string $name): ?string
    {
        $here = ($this->member)($name);
        return $here !== null ? MarkdownSource::mention($here) : null;
    }
}
