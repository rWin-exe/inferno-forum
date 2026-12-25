<?php

declare(strict_types=1);

namespace Inferno\Security\WebAuthn;

final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function decode(mixed $value): string
    {
        if (!is_string($value) || $value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            throw new WebAuthnException('Invalid base64url data.');
        }
        $bytes = base64_decode(strtr($value, '-_', '+/'), true);
        if ($bytes === false) {
            throw new WebAuthnException('Invalid base64url data.');
        }
        return $bytes;
    }
}
