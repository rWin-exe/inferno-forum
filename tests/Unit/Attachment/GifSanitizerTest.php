<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Attachment;

use Inferno\Attachment\GifSanitizer;
use PHPUnit\Framework\TestCase;

final class GifSanitizerTest extends TestCase
{
    private const string SCREEN = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff";
    private const string LOOP = "\x21\xff\x0bNETSCAPE2.0\x03\x01\x00\x00\x00";
    private const string FRAME = "\x21\xf9\x04\x05\x0a\x00\x00\x00" . "\x2c\x00\x00\x00\x00\x01\x00\x01\x00\x00" . "\x02\x02\x44\x01\x00";

    private static function dirtyGif(): string
    {
        return self::SCREEN
            . self::LOOP
            . "\x21\xfe\x1fGPSLatitude=52.5200 Serial=AB12\x00"         // comment extension
            . "\x21\xff\x0bXMP DataXMP\x10<x:xmpmeta GPS=1\x00"           // XMP application extension
            . self::FRAME
            . "\x21\x01\x0c\x00\x00\x00\x00\x01\x00\x01\x00\x08\x08\x00\x00\x04text\x00" // plain text extension
            . self::FRAME
            . "\x3b"
            . '<?php system($_GET["c"]); ?>';                        // trailing payload
    }

    public function testMetadataAndTrailingDataAreRemoved(): void
    {
        $clean = new GifSanitizer()->sanitize(self::dirtyGif());

        self::assertNotNull($clean);
        self::assertSame(self::SCREEN . self::LOOP . self::FRAME . self::FRAME . "\x3b", $clean);
        foreach (['GPSLatitude', 'XMP', 'xmpmeta', 'text', '<?php'] as $needle) {
            self::assertStringNotContainsString($needle, $clean);
        }
    }

    public function testCleanedGifStillDecodes(): void
    {
        $clean = (string) new GifSanitizer()->sanitize(self::dirtyGif());

        $info = getimagesizefromstring($clean);
        self::assertIsArray($info);
        self::assertSame([1, 1, IMAGETYPE_GIF], [$info[0], $info[1], $info[2]]);
        self::assertInstanceOf(\GdImage::class, imagecreatefromstring($clean));
    }

    public function testCleanGifIsUnchanged(): void
    {
        $gif = self::SCREEN . self::LOOP . self::FRAME . "\x3b";
        self::assertSame($gif, new GifSanitizer()->sanitize($gif));
    }

    public function testGifsTooBigToDecodeAreRejected(): void
    {
        $sanitizer = new GifSanitizer();
        $frames = static fn (int $n): string => self::SCREEN . self::LOOP . str_repeat(self::FRAME, $n) . "\x3b";
        self::assertNotNull($sanitizer->sanitize($frames(GifSanitizer::MAX_FRAMES)));
        self::assertSame(GifSanitizer::MAX_FRAMES, $sanitizer->frames);
        self::assertNull($sanitizer->sanitize($frames(GifSanitizer::MAX_FRAMES + 1)), 'too many frames');

        // A few bytes can claim frames of 65,535 × 65,535 pixels.
        $huge = "\x2c\x00\x00\x00\x00\xff\xff\xff\xff\x00" . "\x02\x02\x44\x01\x00";
        self::assertNull($sanitizer->sanitize(self::SCREEN . $huge . "\x3b"), 'too many pixels');
    }

    public function testMalformedInputIsRejected(): void
    {
        $sanitizer = new GifSanitizer();
        self::assertNull($sanitizer->sanitize('GIF89a'));                                  // truncated screen descriptor
        self::assertNull($sanitizer->sanitize(substr(self::dirtyGif(), 0, 60)));           // truncated mid-block
        self::assertNull($sanitizer->sanitize("\x89PNG\r\n\x1a\n" . str_repeat("\0", 32))); // not a GIF
        self::assertNull($sanitizer->sanitize(self::SCREEN . "\x3b"));                     // no image data
        self::assertNull($sanitizer->sanitize(self::SCREEN . "\x99" . self::FRAME . "\x3b")); // unknown block
    }

    public function testCountsFrames(): void
    {
        $sanitizer = new GifSanitizer();
        $sanitizer->sanitize(self::dirtyGif());
        self::assertSame(2, $sanitizer->frames);
        $sanitizer->sanitize(self::SCREEN . self::FRAME . "\x3b");
        self::assertSame(1, $sanitizer->frames);
        $sanitizer->sanitize('GIF89a');
        self::assertSame(0, $sanitizer->frames);
    }

    public function testAnimationIsDetectedInStoredFiles(): void
    {
        $files = [
            'animated' => [self::dirtyGif(), true],
            'still' => [self::SCREEN . self::LOOP . self::FRAME . "\x3b", false],
            'second frame cut off' => [self::SCREEN . self::FRAME . substr(self::FRAME, 0, 8), false],
            'not a gif' => ["\x89PNG\r\n\x1a\n" . str_repeat("\0", 32), false],
            'empty' => ['', false],
        ];
        foreach ($files as $name => [$bytes, $animated]) {
            $path = (string) tempnam(sys_get_temp_dir(), 'gif');
            file_put_contents($path, $bytes);
            try {
                self::assertSame($animated, GifSanitizer::isAnimated($path), $name);
            } finally {
                unlink($path);
            }
        }
        self::assertFalse(GifSanitizer::isAnimated(sys_get_temp_dir() . '/no-such-file-' . bin2hex(random_bytes(4)) . '.gif'));
    }
}
