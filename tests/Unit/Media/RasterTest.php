<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Media;

use GdImage;
use Inferno\Media\Raster;
use Inferno\Tests\Support\Photo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class RasterTest extends TestCase
{
    private string $file = '';

    protected function tearDown(): void
    {
        if ($this->file !== '') {
            unlink($this->file);
        }
    }

    #[DataProvider('orientations')]
    #[RequiresPhpExtension('exif')]
    public function testPhotosStandAsTheCameraWasHeld(int $orientation, int $firstCorner, int $secondCorner): void
    {
        $picture = Raster::read($this->photo($orientation));
        self::assertNotNull($picture);
        [$width, $height] = [imagesx($picture), imagesy($picture)];
        self::assertSame($orientation < 5 ? [80, 48] : [48, 80], [$width, $height]);
        $corners = array_map(
            static function (array $corner) use ($picture): string {
                $colour = imagecolorsforindex($picture, (int) imagecolorat($picture, $corner[0], $corner[1]));
                return match (true) {
                    $colour['red'] > 200 && $colour['blue'] < 60 => 'red',
                    $colour['blue'] > 200 && $colour['red'] < 60 => 'blue',
                    default => 'white',
                };
            },
            [[4, 4], [$width - 5, 4], [$width - 5, $height - 5], [4, $height - 5]],
        );
        self::assertSame(array_replace(['white', 'white', 'white', 'white'], [$firstCorner => 'red', $secondCorner => 'blue']), $corners);
    }

    /**
     * What EXIF calls an orientation, and in which corner the camera's first
     * row begins and ends (0 top left, then clockwise).
     *
     * @return iterable<string, array{int, int, int}>
     */
    public static function orientations(): iterable
    {
        yield 'upright' => [1, 0, 1];
        yield 'mirrored' => [2, 1, 0];
        yield 'upside down' => [3, 2, 3];
        yield 'upside down, mirrored' => [4, 3, 2];
        yield 'to the left, mirrored' => [5, 0, 3];
        yield 'to the left' => [6, 1, 2];
        yield 'to the right, mirrored' => [7, 2, 1];
        yield 'to the right' => [8, 3, 0];
    }

    public function testScalingLeavesColoursAlone(): void
    {
        $image = imagecreatetruecolor(300, 150);
        imagefill($image, 0, 0, 200 << 16 | 30 << 8 | 40);
        foreach ([[100, 50], [170, 85], [256, 128], [600, 300]] as [$width, $height]) {
            $copy = Raster::scaled($image, $width, $height);
            self::assertSame([$width, $height], [imagesx($copy), imagesy($copy)]);
            self::assertSame(200 << 16 | 30 << 8 | 40, imagecolorat($copy, intdiv($width, 2), intdiv($height, 2)), "At {$width} pixels.");
        }
    }

    public function testPicturesFitWithoutBeingEnlarged(): void
    {
        $size = static fn (GdImage $image): array => [imagesx($image), imagesy($image)];
        self::assertSame([100, 50], $size(Raster::within(imagecreatetruecolor(300, 150), 100)));
        self::assertSame([50, 100], $size(Raster::within(imagecreatetruecolor(150, 300), 100)));
        self::assertSame([100, 1], $size(Raster::within(imagecreatetruecolor(300, 1), 100)));
        $small = imagecreatetruecolor(80, 20);
        self::assertSame($small, Raster::within($small, 100));
    }

    public function testAPictureThatNeedsMoreMemoryThanThereIsIsNotRead(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'raster');
        imagepng(imagecreatetruecolor(4000, 3000), $this->file);
        $limit = (string) ini_get('memory_limit');
        try {
            ini_set('memory_limit', (string) (memory_get_usage(true) + 50_000_000));
            self::assertNull(Raster::read($this->file));
        } finally {
            ini_set('memory_limit', $limit);
        }
        self::assertSame(4000, imagesx(Raster::read($this->file) ?? imagecreatetruecolor(1, 1)));
    }

    public function testWhatIsNoPictureIsNotRead(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'raster');
        file_put_contents($this->file, "GIF89a, or so it says");
        self::assertNull(Raster::read($this->file));
    }

    /** A photo whose first row, as the camera wrote it, begins red and ends blue. */
    private function photo(int $orientation): string
    {
        $image = imagecreatetruecolor(80, 48);
        imagefill($image, 0, 0, 0xFFFFFF);
        imagefilledrectangle($image, 0, 0, 15, 15, 0xFF0000);
        imagefilledrectangle($image, 64, 0, 79, 15, 0x0000FF);
        $this->file = (string) tempnam(sys_get_temp_dir(), 'raster');
        file_put_contents($this->file, Photo::jpeg($image, $orientation));
        return $this->file;
    }
}
