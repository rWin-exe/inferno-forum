<?php

declare(strict_types=1);

namespace Inferno\Formatter;

use Dom\Element;
use Dom\HTMLDocument;
use Inferno\Support\Str;

/**
 * Plain text from formatted message HTML that is already stored, for the
 * places that do not re-parse the source: search re-indexing (approval,
 * restore, index rebuild) and excerpts in lists.
 *
 * Blocks end up on separate lines (so words never run together across
 * paragraphs) and entities are decoded. The result is plain text and must
 * be escaped again wherever it is shown.
 */
final class PlainText
{
    private const string BLOCKS = 'p, div, li, ul, ol, h3, h4, h5, pre, table, tr, td, th, blockquote, details, summary, hr';

    /**
     * Text to index: the post's own words, spoilers included (they can be
     * searched for, the snippet does not show them), quoted posts not, so a
     * quote does not make every reply that repeats it a match.
     */
    public static function forSearch(string $html): string
    {
        $body = self::parse($html, 1_048_576);
        if ($body === null) {
            return '';
        }
        foreach ($body->querySelectorAll('blockquote.quote') as $quote) {
            $quote->remove();
        }
        foreach ($body->querySelectorAll('img[alt]') as $image) {
            $image->replaceWith(' ' . $image->getAttribute('alt') . ' ');
        }
        return self::text($body);
    }

    /**
     * The message's own words for a short preview: quotes and spoilers are
     * left out, so a preview never gives away what a spoiler hides.
     */
    public static function forExcerpt(string $html): string
    {
        $body = self::parse($html, 65_536);
        if ($body === null) {
            return '';
        }
        foreach ($body->querySelectorAll('blockquote, details.spoiler') as $hidden) {
            $hidden->remove();
        }
        foreach ($body->querySelectorAll('.spoiler-inline') as $spoiler) {
            $spoiler->replaceWith('…');
        }
        return self::text($body);
    }

    /**
     * The first sentences of a longer text, to stand in for a teaser: its
     * paragraphs in a row, without the headings, lists, tables, code, quotes
     * and spoilers between them.
     */
    public static function opening(string $html, int $length): string
    {
        $body = self::parse($html, 65_536);
        $opening = '';
        foreach ($body->children ?? [] as $block) {
            if ($block->localName !== 'p') {
                continue;
            }
            foreach ($block->querySelectorAll('.spoiler-inline') as $spoiler) {
                $spoiler->replaceWith('…');
            }
            $opening = Str::squish($opening . ' ' . self::text($block));
            if (Str::length($opening) > $length) {
                break;
            }
        }
        return Str::limit($opening !== '' ? $opening : Str::squish(self::forExcerpt($html)), $length);
    }

    private static function parse(string $html, int $maxBytes): ?Element
    {
        if (trim($html) === '') {
            return null;
        }
        $document = HTMLDocument::createFromString(
            '<!doctype html><html><body>' . mb_strcut($html, 0, $maxBytes, 'UTF-8') . '</body></html>',
            LIBXML_NOERROR,
            'UTF-8',
        );
        return $document->body;
    }

    private static function text(Element $body): string
    {
        foreach ($body->querySelectorAll('br') as $break) {
            $break->replaceWith("\n");
        }
        foreach ($body->querySelectorAll(self::BLOCKS) as $block) {
            $block->before("\n");
            $block->after("\n");
        }
        $text = (string) $body->textContent;
        $text = preg_replace('/[ \t\x{00A0}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */', "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        return trim($text);
    }
}
