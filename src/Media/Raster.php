<?php

declare(strict_types=1);

namespace Inferno\Media;

use GdImage;
use Inferno\Support\Value;

/** Uploaded pictures as GD images: standing upright, and scaled without a change to their colours. */
final class Raster
{
    /** Kept free for everything else a request does while it works on a picture. */
    private const int SPARE_BYTES = 16 * 1024 * 1024;

    /**
     * Reads a picture and turns it the way the camera was held. Null when GD
     * cannot read it, or when it takes more memory than PHP may use.
     */
    public static function read(string $path): ?GdImage
    {
        $info = @getimagesize($path);
        if ($info === false) {
            return null;
        }
        $exif = $info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data') ? @exif_read_data($path) : false;
        $orientation = Value::int(is_array($exif) ? ($exif['Orientation'] ?? 1) : 1, 1);
        // Four bytes for each pixel and a little for the decoder; turning the picture takes a second copy.
        $bytes = $info[0] * $info[1] * ($orientation > 2 ? 9 : 5);
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $bytes + self::SPARE_BYTES > $limit - memory_get_usage(true)) {
            return null;
        }
        $image = @imagecreatefromstring((string) file_get_contents($path));
        return $image instanceof GdImage ? self::upright($image, $orientation) : null;
    }

    /** The picture with no side longer than this many pixels: itself if it fits, else a smaller copy. */
    public static function within(GdImage $image, int $longestSide): GdImage
    {
        $ratio = $longestSide / max(imagesx($image), imagesy($image));
        return $ratio >= 1 ? $image : self::scaled($image, (int) round(imagesx($image) * $ratio), (int) round(imagesy($image) * $ratio));
    }

    /** A copy of the picture in another size. (GD's imagescale() makes pictures brighter in its bicubic mode.) */
    public static function scaled(GdImage $image, int $width, int $height): GdImage
    {
        $copy = self::canvas($width, $height);
        imagecopyresampled($copy, $image, 0, 0, 0, 0, imagesx($copy), imagesy($copy), imagesx($image), imagesy($image));
        return $copy;
    }

    /** A transparent true-colour picture to draw on; what is drawn replaces what was there, transparency included. */
    public static function canvas(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        return $image;
    }

    /** @param int $orientation as EXIF counts them: 1 for upright, 2, 4, 5 and 7 for mirrored */
    private static function upright(GdImage $image, int $orientation): GdImage
    {
        $turned = match ($orientation) {
            3, 4 => imagerotate($image, 180, 0),
            5, 6 => imagerotate($image, -90, 0),
            7, 8 => imagerotate($image, 90, 0),
            default => $image,
        };
        if (!$turned instanceof GdImage) {
            return $image;
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            // Some front cameras save what they show: a mirror image.
            imageflip($turned, IMG_FLIP_HORIZONTAL);
        }
        return $turned;
    }
}
