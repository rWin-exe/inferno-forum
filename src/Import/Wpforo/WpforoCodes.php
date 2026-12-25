<?php

declare(strict_types=1);

namespace Inferno\Import\Wpforo;

use Closure;
use Inferno\Import\Markup\BbCodeParser;

/**
 * What wpForo writes into its posts in ways of its own, as plain HTML:
 * quotes that say whose post they are from, spoilers, and files.
 */
final readonly class WpforoCodes
{
    /**
     * @param Closure(int): string $member the name of a member here, by their number there; '' for somebody who is gone
     * @param Closure(int): ?array{address: string, name: string} $file a file of the add-on Advanced Attachments, by its number
     */
    public function __construct(private Closure $member, private Closure $file)
    {
    }

    public function asHtml(string $html): string
    {
        $html = str_contains($html, 'wpforo-attached-file') ? $this->attached($html) : $html;
        // How versions 1 wrote quotes, with a line about whose they are.
        $html = str_contains($html, 'data-postid') || str_contains($html, 'data-userid')
            ? preg_replace_callback(
                '~<blockquote\b([^>]*\bdata-(?:userid|postid)[^>]*)>(?:\s*<div\b[^>]*\bwpforo-post-quote-head\b[^>]*>(?:[^<]|<(?!div\b|/div>)[^>]*>|<div\b[^>]*>(?:[^<]|<(?!div\b|/div>)[^>]*>)*</div>)*</div>)?~i',
                fn (array $m): string => $this->quote($m[1]),
                $html,
            ) ?? $html
            : $html;
        if (!str_contains($html, '[')) {
            return $html;
        }
        $html = preg_replace_callback('~\[attach\b[^\]]*\]\s*(\d[\d,\s]*)\[/attach\]~i', $this->files(...), $html) ?? $html;
        $html = preg_replace_callback('~\[(/?)\s*(quote|spoiler)\b([^\]]*)\]~i', function (array $m): string {
            $isQuote = strtolower($m[2]) === 'quote';
            if ($m[1] !== '') {
                return $isQuote ? '</blockquote>' : '</details>';
            }
            if ($isQuote) {
                return $this->quote($m[3]);
            }
            $title = html_entity_decode(BbCodeParser::attributes($m[3])['title'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return '<details>' . ($title !== '' ? '<summary>' . htmlspecialchars($title, ENT_QUOTES) . '</summary>' : '');
        }, $html) ?? $html;
        return $html;
    }

    /** The beginning of a quote with these attributes. */
    private function quote(string $attributes): string
    {
        $number = static fn (string $name): int => preg_match('/\bdata-' . $name . '\s*=\s*["\']?(\d{1,18})/i', $attributes, $m) === 1 ? (int) $m[1] : 0;
        [$member, $post] = [$number('userid'), $number('postid')];
        return '<blockquote rel="' . htmlspecialchars($member > 0 ? ($this->member)($member) : '', ENT_QUOTES) . '" data-from="' . ($post > 0 ? $post : '') . '">';
    }

    /** The file a post had below its text, and what is left of one that was removed. */
    private function attached(string $html): string
    {
        return preg_replace_callback('~<div\b[^>]*\bwpforo-attached-file\b[^>]*>(.*?)</div>~is', static function (array $m): string {
            if (preg_match('~<a\b[^>]*\bhref\s*=\s*(["\'])(.+?)\1[^>]*>(.*?)</a>~is', $m[1], $link) !== 1) {
                return '';
            }
            $name = trim(html_entity_decode(strip_tags($link[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\u{A0}");
            return self::file(html_entity_decode($link[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $name);
        }, $html) ?? $html;
    }

    /**
     * @param array<string> $m
     */
    private function files(array $m): string
    {
        $html = '';
        foreach (explode(',', $m[1] ?? '') as $number) {
            $file = ($this->file)((int) trim($number));
            $html .= $file !== null ? self::file($file['address'], $file['name']) : '';
        }
        return $html;
    }

    /** A file on a line of its own, written as an image whether it is one or not (see WordPressMarkup::element()). */
    private static function file(string $address, string $name): string
    {
        return "\n\n" . '<img src="' . htmlspecialchars($address, ENT_QUOTES) . '" alt="' . htmlspecialchars($name, ENT_QUOTES) . '">' . "\n\n";
    }
}
