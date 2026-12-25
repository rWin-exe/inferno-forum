<?php

declare(strict_types=1);

namespace Inferno\Link;

use Dom\HTMLDocument;
use Inferno\Support\Str;
use Uri\WhatWg\Url;
use ValueError;

/**
 * What a web page says about itself: the title, description and picture it
 * names for previews (Open Graph, Twitter cards), or else its own title and
 * description. A page that asks search engines not to quote it is not quoted
 * here either.
 */
final readonly class PageSummary
{
    public const int TITLE_LENGTH = 200;
    public const int DESCRIPTION_LENGTH = 300;
    private const int IMAGE_LENGTH = 2048;
    private const int ADDRESS_LENGTH = 2048;

    private function __construct(
        public string $title,
        public string $description,
        public ?string $image,
        /** The address the page calls its own (rel=canonical), if it names one. */
        public ?string $canonical = null,
    ) {
    }

    /** The summary, or null when the page names no title. */
    public static function of(FetchedPage $page): ?self
    {
        $document = self::parse($page);
        $said = [];
        foreach ($document->querySelectorAll('meta[content]') as $meta) {
            $name = strtolower(trim($meta->getAttribute('property') ?? '') ?: trim($meta->getAttribute('name') ?? ''));
            $content = self::text($meta->getAttribute('content') ?? '');
            if ($name !== '' && $content !== '') {
                $said[$name] ??= $content;
            }
        }
        $title = $said['og:title'] ?? $said['twitter:title'] ?? self::text($document->title);
        if ($title === '') {
            return null;
        }
        $robots = array_map(trim(...), explode(',', strtolower($said['robots'] ?? '')));
        $quotes = array_intersect($robots, ['nosnippet', 'max-snippet:0']) === [];
        $image = $said['og:image:secure_url'] ?? $said['og:image'] ?? $said['og:image:url'] ?? $said['twitter:image'] ?? $said['twitter:image:src'] ?? '';
        return new self(
            self::cut($title, self::TITLE_LENGTH),
            $quotes ? self::cut($said['og:description'] ?? $said['twitter:description'] ?? $said['description'] ?? '', self::DESCRIPTION_LENGTH) : '',
            in_array('noimageindex', $robots, true) ? null : self::image($image, $page->url),
            self::canonical($document, $page->url),
        );
    }

    /** The header's character set wins over the page's own, as in browsers; one nobody knows counts for nothing. */
    private static function parse(FetchedPage $page): HTMLDocument
    {
        if (preg_match('/;\s*charset\s*=\s*["\']?([A-Za-z0-9_:.-]{1,40})/i', $page->contentType, $m) === 1) {
            try {
                return HTMLDocument::createFromString($page->html, LIBXML_NOERROR, $m[1]);
            } catch (ValueError) {
                // Let the page tell.
            }
        }
        return HTMLDocument::createFromString($page->html, LIBXML_NOERROR);
    }

    /** One line without control characters, or characters that turn the reading direction around. */
    private static function text(string $value): string
    {
        return Str::squish(Str::clean($value, multiline: false));
    }

    /** Cut at a word; a text of many marks on few letters fits its column too. */
    private static function cut(string $text, int $length): string
    {
        return mb_substr(Str::limit($text, $length - 1), 0, $length);
    }

    private static function image(string $address, string $pageUrl): ?string
    {
        return self::absolute($address, $pageUrl, self::IMAGE_LENGTH);
    }

    private static function canonical(HTMLDocument $document, string $pageUrl): ?string
    {
        $link = $document->querySelector('link[rel~="canonical" i][href]');
        return $link !== null ? self::absolute(trim($link->getAttribute('href') ?? ''), $pageUrl, self::ADDRESS_LENGTH) : null;
    }

    private static function absolute(string $address, string $pageUrl, int $maxLength): ?string
    {
        $url = $address !== '' ? Url::parse($address, Url::parse($pageUrl)) : null;
        if ($url === null || !in_array($url->getScheme(), ['http', 'https'], true) || ($url->getUsername() ?? '') !== '' || ($url->getPassword() ?? '') !== '') {
            return null;
        }
        $absolute = $url->toAsciiString();
        return strlen($absolute) <= $maxLength ? $absolute : null;
    }
}
