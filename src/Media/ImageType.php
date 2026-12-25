<?php

declare(strict_types=1);

namespace Inferno\Media;

/**
 * Recognises the raster formats the image proxy serves, by their bytes and
 * not by what a server claims. SVG is deliberately not one of them: it can
 * carry scripts. Images whose dimensions would make a browser decode
 * gigabytes are refused as well.
 */
final class ImageType
{
    public const int MAX_SIDE = 20_000;
    public const int MAX_PIXELS = 50_000_000;

    private const array EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
    ];

    public static function sniff(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return 'image/gif';
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (substr($bytes, 4, 4) === 'ftyp' && in_array(substr($bytes, 8, 4), ['avif', 'avis'], true)) {
            return 'image/avif';
        }
        return null;
    }

    /**
     * Whether a browser can show the image without decoding an absurd number
     * of pixels. Formats PHP cannot measure pass.
     */
    public static function reasonableSize(string $bytes): bool
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false) {
            return true;
        }
        [$width, $height] = $size;
        return $width <= self::MAX_SIDE && $height <= self::MAX_SIDE && $width * $height <= self::MAX_PIXELS;
    }

    public static function extension(string $type): string
    {
        return self::EXTENSIONS[$type] ?? 'bin';
    }
}
