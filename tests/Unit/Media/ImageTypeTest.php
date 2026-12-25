<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Media;

use Inferno\Media\ImageType;
use PHPUnit\Framework\TestCase;

final class ImageTypeTest extends TestCase
{
    public function testRecognisesRasterFormatsByTheirBytes(): void
    {
        self::assertSame('image/jpeg', ImageType::sniff("\xFF\xD8\xFF\xE0rest"));
        self::assertSame('image/png', ImageType::sniff("\x89PNG\r\n\x1A\nrest"));
        self::assertSame('image/gif', ImageType::sniff('GIF89a...'));
        self::assertSame('image/gif', ImageType::sniff('GIF87a...'));
        self::assertSame('image/webp', ImageType::sniff('RIFF' . pack('V', 100) . 'WEBPVP8 '));
        self::assertSame('image/avif', ImageType::sniff("\0\0\0\x1Cftypavif\0\0\0\0"));
        self::assertSame('image/avif', ImageType::sniff("\0\0\0\x1Cftypavis\0\0\0\0"));
    }

    public function testRefusesEverythingElse(): void
    {
        foreach (['<svg xmlns="http://www.w3.org/2000/svg"/>', '<?xml version="1.0"?><svg/>', '<!doctype html>', 'BM....', '', "%PDF-1.7", "\0\0\0\x1Cftypmp42"] as $bytes) {
            self::assertNull(ImageType::sniff($bytes), $bytes);
        }
    }

    public function testRefusesImagesWithAbsurdDimensions(): void
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $png = static fn (int $w, int $h): string => "\x89PNG\r\n\x1A\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0)) . $chunk('IEND', '');
        self::assertTrue(ImageType::reasonableSize($png(4000, 3000)));
        self::assertFalse(ImageType::reasonableSize($png(30000, 30000)));
        self::assertFalse(ImageType::reasonableSize($png(25000, 10)));
        self::assertFalse(ImageType::reasonableSize($png(10000, 6000)));
        // What PHP cannot measure passes; the browser decides.
        self::assertTrue(ImageType::reasonableSize("\0\0\0\x1Cftypavif"));
    }
}
