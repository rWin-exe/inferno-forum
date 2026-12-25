<?php

declare(strict_types=1);

namespace Inferno\Auth;

use SensitiveParameter;

/**
 * Time-based one-time passwords (RFC 6238, HMAC-SHA1, 6 digits, 30 s),
 * compatible with all common authenticator apps.
 */
final class Totp
{
    public const int DIGITS = 6;
    public const int PERIOD = 30;
    private const string BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** 160-bit secret, Base32 encoded (RFC 4226 recommendation). */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function step(int $timestamp): int
    {
        return intdiv($timestamp, self::PERIOD);
    }

    public function code(#[SensitiveParameter] string $secret, int $step): string
    {
        $key = self::base32Decode($secret);
        $hmac = hash_hmac('sha1', pack('J', $step), $key, true);
        // RFC 4226, section 5.3: 31 bits from the offset the last byte gives.
        $offset = ord($hmac[19]) & 0x0F;
        $binary = (ord($hmac[$offset]) & 0x7F) << 24 | ord($hmac[$offset + 1]) << 16 | ord($hmac[$offset + 2]) << 8 | ord($hmac[$offset + 3]);
        return str_pad((string) ($binary % 10 ** self::DIGITS), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Verifies a code within ±$window steps. Returns the matched step, or
     * null. Steps at or before $lastUsedStep are rejected (no replay).
     */
    public function verify(#[SensitiveParameter] string $secret, string $code, int $timestamp, int $lastUsedStep = 0, int $window = 1): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{' . self::DIGITS . '}$/', $code) !== 1) {
            return null;
        }
        $current = self::step($timestamp);
        $matched = null;
        // Check every candidate (no early exit) to keep timing independent of the match position.
        for ($step = $current - $window; $step <= $current + $window; $step++) {
            if (hash_equals($this->code($secret, $step), $code) && $step > $lastUsedStep) {
                $matched ??= $step;
            }
        }
        return $matched;
    }

    public function provisioningUri(string $secret, string $account, string $issuer): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return 'otpauth://totp/' . $label . '?' . http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function base32Encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $output = '';
        foreach (str_split($bits, 5) as $chunk) {
            $output .= self::BASE32[(int) bindec(str_pad($chunk, 5, '0'))];
        }
        return $output;
    }

    public static function base32Decode(string $data): string
    {
        $data = strtoupper(rtrim(preg_replace('/[\s-]/', '', $data) ?? '', '='));
        $bits = '';
        foreach (str_split($data) as $char) {
            $value = strpos(self::BASE32, $char);
            if ($value === false) {
                return '';
            }
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }
        $output = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $output .= chr((int) bindec($byte) & 0xFF);
            }
        }
        return $output;
    }
}
