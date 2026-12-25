<?php

declare(strict_types=1);

namespace Inferno\Import\Markup;

use Closure;

/**
 * What the importers of forums that keep posts as Markdown have in common:
 * its lines, the text outside `code`, the HTML members wrote in it, and
 * mentions as the board writes them.
 */
final class MarkdownSource
{
    /** @var array<string, string> what Markdown has no other words for, and what stands for it */
    private const array HTML = [
        '~<(b|strong)>(.+?)</\1>~is' => '**$2**', '~<(i|em)>(.+?)</\1>~is' => '*$2*', '~<(s|strike|del)>(.+?)</\1>~is' => '~~$2~~',
        '~<(code|kbd)>(.+?)</\1>~is' => '`$2`',
        '~<a\s[^>]*?href="(https?://[^"\s]+|/[^"\s]*)"[^>]*>(.+?)</a>~is' => '[$2]($1)',
        '~<img\s[^>]*?src="(https?://[^"\s]+|/[^"\s]*)"[^>]*?/?>~is' => '![]($1)',
        '~<(?:video|audio|iframe|source)\s[^>]*?src="(https?://[^"\s]+)"[^>]*>~i' => '$1',
        '~</?(?:u|ins|sup|sub|small|big|mark|abbr|span|font|div|p|center|cite|q|a|video|audio|iframe|source|table|thead|tbody|tfoot|tr|th|td|ul|ol|li|h[1-6]|blockquote|pre|section|article|aside|figure|figcaption|dl|dt|dd|caption|time|var|samp|details|summary|picture)(?:\s[^>]*)?>~i' => '',
        '~<hr\s*/?>~i' => '---',
    ];

    /** @return list<string> */
    public static function lines(string $markdown): array
    {
        return explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown));
    }

    /** The run of backticks or tildes that begins a code block on this line, or null. */
    public static function fence(string $line): ?string
    {
        return preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m) === 1 ? $m[1] : null;
    }

    /** Whether the line ends the code block that $fence began. */
    public static function endsFence(string $line, string $fence): bool
    {
        return preg_match('/^ {0,3}' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}\s*$/', $line) === 1;
    }

    /**
     * Changes a line's text, but not its `code`.
     *
     * @param Closure(string): string $apply
     */
    public static function outsideCode(string $line, Closure $apply): string
    {
        if (!str_contains($line, '`')) {
            return $apply($line);
        }
        $parts = preg_split('/(`+)/', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$line];
        $out = '';
        $count = count($parts);
        for ($i = 0; $i < $count; $i++) {
            $part = $parts[$i];
            if ($i % 2 === 1) {
                // A run of backticks opens a code span when the same run closes it later on the line.
                for ($j = $i + 2; $j < $count; $j += 2) {
                    if ($parts[$j] === $part) {
                        $out .= implode('', array_slice($parts, $i, $j - $i + 1));
                        $i = $j;
                        continue 2;
                    }
                }
                $out .= $part;
                continue;
            }
            $out .= $apply($part);
        }
        return $out;
    }

    /**
     * HTML within a line as Markdown, or as its text where Markdown has no
     * words for it.
     *
     * @param bool $table whether the line is a row of a table, which has to stay one line
     */
    public static function html(string $text, bool $table = false): string
    {
        if (!str_contains($text, '<')) {
            return $text;
        }
        $text = preg_replace('/<!--.*?-->/s', '', $text) ?? $text;
        foreach (self::HTML as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }
        return preg_replace('~<br\s*/?>~i', $table ? ' ' : "\n", $text) ?? $text;
    }

    /** A mention of a member by their name here: @jane_doe, @"Jane Doe". */
    public static function mention(string $name): string
    {
        return preg_match('/^[\p{L}\p{N}][\p{L}\p{M}\p{N}_.\-]*$/u', $name) === 1 && preg_match('/[._-]$/', $name) !== 1
            ? '@' . $name
            : '@"' . str_replace('"', '', $name) . '"';
    }
}
