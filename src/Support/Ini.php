<?php

declare(strict_types=1);

namespace Inferno\Support;

/**
 * Sizes php.ini allows. Hosting packages often set less than the board does,
 * and PHP turns down what is larger before the board sees it.
 */
final class Ini
{
    /** A size setting ("8M", "1G", "-1") in bytes; -1 means no limit. */
    public static function bytes(string $setting): int
    {
        $setting = trim($setting);
        if ($setting === '' || $setting === '-1') {
            return -1;
        }
        $number = (int) $setting;
        return match (strtolower(substr($setting, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /** The largest request with a form that PHP reads. Of a larger one, nothing arrives, no field and no file. */
    public static function largestRequest(): int
    {
        $limit = self::bytes((string) ini_get('post_max_size'));
        return $limit > 0 ? $limit : PHP_INT_MAX;
    }

    /** The largest file PHP takes. */
    public static function largestUpload(): int
    {
        $limit = self::bytes((string) ini_get('upload_max_filesize'));
        return min($limit > 0 ? $limit : PHP_INT_MAX, self::largestRequest());
    }
}
