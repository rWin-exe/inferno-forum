<?php

declare(strict_types=1);

namespace Inferno\Import\Markup;

use Closure;

/**
 * BBCode among HTML: what plugins brought to bbPress (GD bbPress Tools,
 * bbPress2 BBCode), and how IP.Board 3 kept its posts. Quotes say whose
 * words they are. Where a forum had none of it, "[b]" was text.
 */
final class CodesInHtml
{
    /** BBCode => HTML of the same; what only changes looks leaves its text. */
    private const array CODES = [
        'b' => 'b', 'strong' => 'b', 'i' => 'i', 'em' => 'i', 's' => 's', 'strike' => 's', 'del' => 's', 'pre' => 'pre', 'list' => 'ul', 'ul' => 'ul', 'ol' => 'ol', 'li' => 'li', 'blockquote' => 'blockquote',
        'spoiler' => 'details', 'hide' => 'details', 'hr' => 'hr', '*' => 'li',
        'u' => '', 'sub' => '', 'sup' => '', 'center' => '', 'left' => '', 'right' => '', 'justify' => '', 'reverse' => '', 'div' => '', 'area' => '', 'border' => '', 'size' => '', 'color' => '', 'highlight' => '',
        'font' => '', 'heading' => 'h3', 'google' => '',
    ];

    /** The codes among HTML as HTML. */
    public static function asHtml(string $html): string
    {
        if (!str_contains($html, '[')) {
            return $html;
        }
        $quoted = static fn (string $value): string => htmlspecialchars(html_entity_decode(trim($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES);
        // Codes whose text is no text.
        $html = preg_replace('~\[note\b[^\]]*\].*?\[/note\]~is', '', $html) ?? $html;
        $html = preg_replace_callback('~\[(img|youtube|vimeo|email)\b([^\]]*)\]\s*([^\[\s]+?)\s*\[/\1\]~i', static function (array $m) use ($quoted): string {
            $value = $quoted($m[3]);
            return match (strtolower($m[1])) {
                'img' => '<img src="' . $value . '" alt="' . $quoted(BbCodeParser::attributes($m[2])['alt'] ?? '') . '">',
                'email' => '<a href="mailto:' . $value . '">' . $value . '</a>',
                default => "\n\n" . (str_contains($value, '/') ? $value : (strtolower($m[1]) === 'vimeo' ? 'https://vimeo.com/' : 'https://www.youtube.com/watch?v=') . $value) . "\n\n",
            };
        }, $html) ?? $html;
        $html = preg_replace_callback('~\[url\]\s*([^\[\s]+?)\s*\[/url\]~i', static fn (array $m): string => '<a href="' . $quoted($m[1]) . '">' . $quoted($m[1]) . '</a>', $html) ?? $html;
        return preg_replace_callback('~\[(/?)([a-z]+|\*)((?:=|\s)[^\]\n]*)?\]~i', static function (array $m) use ($quoted): string {
            $name = strtolower($m[2]);
            $attributes = $m[1] === '' ? BbCodeParser::attributes(html_entity_decode($m[3] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8')) : [];
            if ($name === 'url') {
                return $m[1] !== '' ? '</a>' : '<a href="' . $quoted($attributes['default'] ?? $attributes['href'] ?? '') . '">';
            }
            if ($name === 'quote') {
                $said = $attributes['default'] ?? $attributes['author'] ?? $attributes['name'] ?? '';
                return $m[1] !== '' ? '</blockquote>' : '<blockquote rel="' . $quoted($said) . '" data-from="' . $quoted($attributes['quote'] ?? $attributes['post'] ?? '') . '">';
            }
            $tag = self::CODES[$name] ?? null;
            return $tag === null ? $m[0] : ($tag === '' ? '' : "<{$m[1]}{$tag}>");
        }, $html) ?? $html;
    }

    /**
     * Changes a text, but not what stands in code.
     *
     * @param Closure(string): string $change
     */
    public static function outsideCode(string $html, Closure $change): string
    {
        $parts = preg_split('~(<pre\b.*?</pre>|<code\b.*?</code>)~is', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        foreach ($parts as $index => $part) {
            if ($index % 2 === 0 && $part !== '') {
                $parts[$index] = $change($part);
            }
        }
        return implode('', $parts);
    }
}
