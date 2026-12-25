<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Formatter\PlainText;
use Inferno\Support\Str;

/** Works out what stands around an article's text: its contents, its length and the start of it. */
final class ArticleText
{
    /** With fewer headings, a list of them says nothing the eye does not see anyway. */
    private const int CONTENTS_FROM = 3;

    /**
     * Puts the text's headings right below the title, whichever level the
     * author began with, gives them addresses and lists them. Headings inside
     * quotes and spoilers are left alone: they are somebody else's, or hidden.
     *
     * @return array{html: string, contents: list<array{id: string, depth: int, text: string}>}
     */
    public static function withContents(string $html): array
    {
        $parts = preg_split('~(</?(?:blockquote|details)\b[^>]*>|<h[345]>.*?</h[345]>)~s', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        $headings = [];
        $taken = [];
        $enclosed = 0;
        foreach ($parts as $i => $part) {
            // Every second part is a delimiter; the text in between stays as it is.
            if ($i % 2 === 0) {
                continue;
            }
            if (!str_starts_with($part, '<h')) {
                $enclosed = max(0, $enclosed + (str_starts_with($part, '</') ? -1 : 1));
                continue;
            }
            $text = $enclosed === 0 ? Str::squish(PlainText::forExcerpt($part)) : '';
            if ($text === '') {
                continue;
            }
            $id = $wanted = 'section-' . (Str::slug($text, 60) ?: (string) (count($headings) + 1));
            for ($n = 2; isset($taken[$id]); $n++) {
                $id = $wanted . '-' . $n;
            }
            $taken[$id] = true;
            $headings[$i] = ['id' => $id, 'level' => (int) $part[2], 'text' => $text];
        }
        if ($headings === []) {
            return ['html' => $html, 'contents' => []];
        }
        $top = min(array_column($headings, 'level'));
        $contents = [];
        foreach ($headings as $i => ['id' => $id, 'level' => $level, 'text' => $text]) {
            $depth = $level - $top + 1;
            $tag = 'h' . ($depth + 1);
            // Quoting this part puts the level back that the author wrote.
            $parts[$i] = "<{$tag} id=\"{$id}\" data-level=\"" . ($level - 2) . '">' . substr($parts[$i], 4, -5) . "</{$tag}>";
            // Two levels are enough for an overview.
            if ($depth <= 2) {
                $contents[] = ['id' => $id, 'depth' => $depth, 'text' => $text];
            }
        }
        return ['html' => implode('', $parts), 'contents' => count($headings) >= self::CONTENTS_FROM ? $contents : []];
    }

    /** How many words the text has, its spoilers included, quotes from elsewhere not. */
    public static function words(string $html): int
    {
        $text = PlainText::forSearch($html);
        // Chinese and Japanese are written without spaces: about 1.6 characters there are read in the time of one word.
        $dense = preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $text) ?: 0;
        if ($dense > 0) {
            $text = preg_replace('/[\p{Han}\p{Hiragana}\p{Katakana}]+/u', ' ', $text) ?? $text;
        }
        return (preg_match_all('/[\p{L}\p{N}][\p{L}\p{M}\p{N}\'’\-]*/u', $text) ?: 0) + (int) round($dense / 1.6);
    }
}
