<?php

declare(strict_types=1);

namespace Inferno\Push;

/** Base64url without padding (RFC 4648, section 5), as Web Push uses it. */
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    /** The decoded bytes, or null for anything that is not base64url. */
    public static function decode(string $text): ?string
    {
        $text = rtrim($text, '=');
        if ($text === '') {
            return null;
        }
        try {
            return sodium_base642bin($text, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (\SodiumException) {
            return null;
        }
    }
}
