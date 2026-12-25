<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use GdImage;

/** Photos as cameras write them, with a note on how the camera was held. */
final class Photo
{
    /** @param int $orientation as EXIF counts them: 1 for upright, 6 for turned to the left, … */
    public static function jpeg(GdImage $image, int $orientation = 1): string
    {
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();
        // EXIF data of one entry: tag 0x0112, a short number.
        $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0" . chr($orientation) . "\0\0\0\0\0\0";
        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    }
}
