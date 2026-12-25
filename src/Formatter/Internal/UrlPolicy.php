<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

use Uri\WhatWg\Url;

/**
 * Decides which user supplied URLs may be emitted, and in which form.
 *
 * URLs are parsed with the WHATWG URL Standard parser (PHP 8.5 URI
 * extension) — the same algorithm browsers use — so obfuscations such as
 * "java\tscript:", leading control characters or mixed case schemes are
 * normalised before the scheme allowlist is applied. Output is the
 * normalised ASCII serialisation (IDN hosts as punycode).
 *
 * @internal
 */
final class UrlPolicy
{
    private const array LINK_SCHEMES = ['http', 'https', 'mailto'];
    private const array IMAGE_SCHEMES = ['http', 'https'];
    private const int MAX_LENGTH = 2048;

    private ?Url $base = null;
    private string $siteHost;

    /**
     * @param string $directory the directory of the website the board is in, '' at its top
     */
    public function __construct(string $siteHost = '', private readonly string $directory = '')
    {
        $this->siteHost = '';
        if ($siteHost !== '') {
            $parsed = Url::parse('https://' . $siteHost . '/');
            if ($parsed !== null && $parsed->getAsciiHost() !== null) {
                $this->siteHost = strtolower($parsed->getAsciiHost());
            }
        }
    }

    /**
     * A link someone wrote. A path such as "/pages/rules" means the board,
     * wherever on its website that is.
     *
     * @return array{href: string, internal: bool}|null
     */
    public function link(string $raw): ?array
    {
        $link = $this->check($raw, self::LINK_SCHEMES, allowRelative: true);
        return $link !== null && $link['href'][0] === '/' ? [...$link, 'href' => $this->directory . $link['href']] : $link;
    }

    public function image(string $raw): ?string
    {
        return $this->check($raw, self::IMAGE_SCHEMES, allowRelative: false)['href'] ?? null;
    }

    /**
     * An image address with whether it is on this board, and its host.
     *
     * @return array{href: string, internal: bool, host: string}|null
     */
    public function imageTarget(string $raw): ?array
    {
        $url = $this->check($raw, self::IMAGE_SCHEMES, allowRelative: false);
        if ($url === null) {
            return null;
        }
        return [...$url, 'host' => (string) Url::parse($url['href'])?->getAsciiHost()];
    }

    /**
     * URLs produced by the application (attachment and profile links):
     * relative paths or http(s) only.
     */
    public function trusted(string $raw): ?string
    {
        return $this->check($raw, self::IMAGE_SCHEMES, allowRelative: true)['href'] ?? null;
    }

    public function isInternalHost(?string $host): bool
    {
        return $host !== null && $this->siteHost !== '' && strtolower($host) === $this->siteHost;
    }

    /**
     * CommonMark link destination decoding: backslash escapes and entity references.
     */
    public static function decode(string $raw): string
    {
        $raw = preg_replace('/\\\\([!-\/:-@\[-`{-~])/', '$1', $raw) ?? $raw;
        return html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @param list<string> $schemes
     * @return array{href: string, internal: bool}|null
     */
    private function check(string $raw, array $schemes, bool $allowRelative): ?array
    {
        $raw = trim($raw, " \t\n\r\0\x0B\f");
        if ($raw === '' || strlen($raw) > self::MAX_LENGTH) {
            return null;
        }

        if ($raw[0] === '/' || $raw[0] === '\\') {
            if (!$allowRelative || !preg_match('~^/(?![/\\\\])~', $raw)) {
                return null; // protocol-relative or backslash tricks
            }
            $this->base ??= Url::parse('https://' . ($this->siteHost !== '' ? $this->siteHost : 'site.invalid') . '/');
            $url = $this->base === null ? null : Url::parse($raw, $this->base);
            if ($url === null || $url->getAsciiHost() !== $this->base->getAsciiHost()) {
                return null;
            }
            $href = $url->getPath()
                . ($url->getQuery() !== null ? '?' . $url->getQuery() : '')
                . ($url->getFragment() !== null ? '#' . $url->getFragment() : '');
            // Resolving dot segments can turn "/.//evil.example" into "//evil.example",
            // which browsers read as a link to another host: check the result again.
            if (!preg_match('~^/(?![/\\\\])~', $href)) {
                return null;
            }
            return ['href' => $href, 'internal' => true];
        }

        $url = Url::parse($raw);
        if ($url === null || !in_array($url->getScheme(), $schemes, true)) {
            return null;
        }
        if (in_array($url->getScheme(), ['http', 'https'], true)) {
            $host = $url->getAsciiHost();
            if ($host === null || $host === '') {
                return null;
            }
            // Credentials in links are a phishing staple ("https://bank.com@evil.example").
            if (($url->getUsername() ?? '') !== '' || ($url->getPassword() ?? '') !== '') {
                return null;
            }
            return ['href' => $url->toAsciiString(), 'internal' => $this->isInternalHost($host)];
        }

        return ['href' => $url->toAsciiString(), 'internal' => false];
    }
}
