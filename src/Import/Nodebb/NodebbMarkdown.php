<?php

declare(strict_types=1);

namespace Inferno\Import\Nodebb;

use Closure;
use Inferno\Import\Markup\MarkdownSource;

/**
 * NodeBB's Markdown as the board's. Most of it is the same Markdown; what
 * differs is how NodeBB marks where a quote comes from, its uploads and
 * its mentions:
 *
 *  - A quote starts with a line naming the author and linking to the post,
 *    in the language of whoever quoted ("@jane said in [Title](/post/12):",
 *    "@jane [sagte](/post/12):"), inside the quote or, in older versions,
 *    just above it. It becomes [quote="Jane" post=…] with the post here.
 *  - Uploaded files are links below /assets/uploads/files/; those the import
 *    brought over become [attach=…].
 *  - Mentions name the member's address name ("@jane-doe"); they become the
 *    member's name here ("@\"Jane Doe\"").
 *
 * Code (fenced blocks and `spans`) is left as it is.
 */
final class NodebbMarkdown
{
    private const string UPLOAD = '~(!?)\[((?:[^\[\]\n]|\[[^\[\]\n]*\])*)\]\(\s*<?((?:https?://[^\s/)>]+)?(?:/[^\s)>]*?)?/(?:assets/)?uploads/(files/[^\s)>"?#]+))(?:[?#][^\s)>]*)?>?(?:\s+"[^"\n]*")?\s*\)~u';
    private const string MENTION = '/(?<=^|[\s(\[{<>"\'*_~!?,;])@([\p{L}\p{N}][\p{L}\p{M}\p{N}_.\-]{0,99})/u';

    /** @var array<string, true>|null upload paths found, while uploads() looks for them */
    private ?array $found = null;

    /**
     * @param Closure(int): ?array{id: int, username: string} $post a NodeBB post id => that post here and its author's name
     * @param Closure(string): ?string $member a member's address name in NodeBB => their name here
     * @param array<string, string> $emoji the community's own emoji that go by another name here: ":fireplace:" => ":camp_fire:"
     */
    public function __construct(private readonly Closure $post, private readonly Closure $member, private readonly array $emoji = [])
    {
    }

    /**
     * The uploaded files the text links to, as paths below NodeBB's upload
     * directory ("files/1685368788211-cat.png"); not those in code.
     *
     * @return list<string>
     */
    public function uploads(string $markdown): array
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
     * @param array<string, int> $attachments upload path ("files/…", as uploads() names it) => attachment here
     */
    public function convert(string $markdown, array $attachments = []): string
    {
        return rtrim(implode("\n", $this->blocks(MarkdownSource::lines($markdown), $attachments, 0)));
    }

    /**
     * @param list<string> $lines
     * @param array<string, int> $attachments
     * @return list<string>
     */
    private function blocks(array $lines, array $attachments, int $depth): array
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
            if ($fence !== null) {
                $out[] = $line;
                continue;
            }

            // An older NodeBB wrote who is quoted on the line above the quote.
            $above = !self::isQuoted($line) && $i + 1 < $count && self::isQuoted($lines[$i + 1]) && $depth < 20 ? self::header($line) : null;
            if ($above !== null || self::isQuoted($line)) {
                $start = $above !== null ? $i + 1 : $i;
                $end = $start;
                $body = [];
                while ($end < $count && self::isQuoted($lines[$end])) {
                    $body[] = self::unquote($lines[$end]);
                    $end++;
                }
                $header = $above;
                if ($header === null && $depth < 20 && ($header = self::header($body[0])) !== null) {
                    array_shift($body);
                }
                if ($header === null) {
                    // A quote that does not say where it is from stays as it is.
                    foreach (array_slice($lines, $start, $end - $start) as $quoted) {
                        $out[] = $this->inline($quoted, $attachments);
                    }
                } else {
                    while ($body !== [] && trim($body[0]) === '') {
                        array_shift($body);
                    }
                    while ($body !== [] && trim($body[array_key_last($body)]) === '') {
                        array_pop($body);
                    }
                    if ($out !== [] && trim($out[array_key_last($out)]) !== '') {
                        $out[] = '';
                    }
                    $out[] = $this->found !== null ? '[quote]' : $this->open($header);
                    array_push($out, ...$this->blocks($body, $attachments, $depth + 1));
                    $out[] = '[/quote]';
                    if ($end < $count && trim($lines[$end]) !== '') {
                        $out[] = '';
                    }
                }
                $i = $end - 1;
                continue;
            }
            $out[] = $this->inline($line, $attachments);
        }
        return $out;
    }

    /**
     * Who a quote is from, if the line says it: it links to /post/<id> and ends with a colon, in
     * whatever language; "@name" in it is the member (a member quoting themselves has no "@").
     *
     * @return array{name: string, post: int}|null
     */
    private static function header(string $line): ?array
    {
        $line = trim($line);
        if ($line === '' || strlen($line) > 500 || preg_match('/[:：]$/u', $line) !== 1
            || preg_match('~\]\(\s*<?(?:https?://[^\s/)>]+)?(?:/[^\s)>]*?)?/post/([1-9][0-9]{0,17})>?(?:\s+"[^"\n]*")?\s*\)~', $line, $link) !== 1) {
            return null;
        }
        preg_match(self::MENTION, $line, $who);
        return ['name' => rtrim($who[1] ?? '', '._-'), 'post' => (int) $link[1]];
    }

    /**
     * @param array{name: string, post: int} $header
     */
    private function open(array $header): string
    {
        $quoted = ($this->post)($header['post']);
        $name = $quoted['username'] ?? ($header['name'] !== '' ? (($this->member)(mb_strtolower($header['name'])) ?? $header['name']) : '');
        $name = mb_substr(trim(str_replace(['"', ']', "\n"], '', $name)), 0, 100);
        return '[quote' . ($name !== '' ? '="' . $name . '"' : '') . ($quoted !== null ? ' post=' . $quoted['id'] : '') . ']';
    }

    /**
     * A line's text outside `code`: uploads and mentions as the board writes them.
     *
     * @param array<string, int> $attachments
     */
    private function inline(string $line, array $attachments): string
    {
        if (!str_contains($line, 'uploads/') && !str_contains($line, '@') && ($this->emoji === [] || !str_contains($line, ':'))) {
            return $line;
        }
        return MarkdownSource::outsideCode($line, fn (string $text): string => $this->text($text, $attachments));
    }

    /**
     * @param array<string, int> $attachments
     */
    private function text(string $text, array $attachments): string
    {
        $text = preg_replace_callback(self::UPLOAD, function (array $m) use ($attachments): string {
            $path = rawurldecode($m[4]);
            if ($this->found !== null) {
                $this->found[$path] = true;
            }
            return isset($attachments[$path]) ? '[attach=' . $attachments[$path] . ']' : $m[0];
        }, $text) ?? $text;
        if ($this->found !== null) {
            return $text;
        }
        $text = $this->emoji === [] ? $text : strtr($text, $this->emoji);
        if (!str_contains($text, '@')) {
            return $text;
        }
        return preg_replace_callback(self::MENTION, function (array $m): string {
            $slug = rtrim($m[1], '._-');
            $name = ($this->member)(mb_strtolower($slug));
            if ($name === null) {
                return $m[0];
            }
            return MarkdownSource::mention($name) . substr($m[1], strlen($slug));
        }, $text) ?? $text;
    }

    private static function isQuoted(string $line): bool
    {
        return preg_match('/^ {0,3}>/', $line) === 1;
    }

    /** A quoted line without its ">" (and the space after it). */
    private static function unquote(string $line): string
    {
        return preg_replace('/^ {0,3}> ?/', '', $line, 1) ?? $line;
    }
}
