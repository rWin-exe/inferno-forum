<?php

declare(strict_types=1);

namespace Inferno\Website;

use Uri\WhatWg\Url;

/**
 * The address of a page on a website, written the same way every time: no
 * place on the page, and none of the parameters newsletters and social
 * networks add to follow readers around.
 */
final class PageAddress
{
    public const int MAX_LENGTH = 1000;
    private const string TRACKING = '/^(?:utm_[a-z_]+|fbclid|gclid|gbraid|wbraid|dclid|msclkid|yclid|twclid|ttclid|igshid|mc_cid|mc_eid|mtm_[a-z_]+|pk_[a-z_]+|_hs[a-z]+|ref_src)$/i';

    /** The page's address, or null when it is none a page can have. */
    public static function of(string $address): ?string
    {
        $url = strlen($address) <= 4 * self::MAX_LENGTH ? self::parse($address) : null;
        if ($url === null) {
            return null;
        }
        $query = $url->getQuery();
        if ($query !== null) {
            $kept = array_filter(explode('&', $query), static fn (string $pair): bool => $pair !== ''
                && preg_match(self::TRACKING, urldecode(explode('=', $pair, 2)[0])) !== 1);
            $url = $url->withQuery($kept === [] ? null : implode('&', $kept));
        }
        $plain = $url->withFragment(null)->toAsciiString();
        return strlen($plain) <= self::MAX_LENGTH ? $plain : null;
    }

    /** Where the page is: "https://blog.example", with the port when it is not the usual one. */
    public static function origin(string $address): ?string
    {
        $url = self::parse($address);
        return $url === null ? null : $url->getScheme() . '://' . $url->getAsciiHost() . ($url->getPort() !== null ? ':' . $url->getPort() : '');
    }

    /** Page addresses are of the web and hold no name or password. */
    private static function parse(string $address): ?Url
    {
        $url = Url::parse(trim($address));
        return $url !== null && in_array($url->getScheme(), ['http', 'https'], true) && ($url->getAsciiHost() ?? '') !== ''
            && ($url->getUsername() ?? '') === '' && ($url->getPassword() ?? '') === '' ? $url : null;
    }
}
