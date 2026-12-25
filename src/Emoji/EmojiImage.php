<?php

declare(strict_types=1);

namespace Inferno\Emoji;

use GdImage;
use Inferno\Appearance\LookFiles;
use Inferno\Attachment\GifSanitizer;
use Inferno\Media\Raster;
use Inferno\Storage\StorageException;

/**
 * Makes an emoji's files from a picture somebody chose. Still pictures are
 * decoded and encoded again as WebP, scaled down to fit; an animated GIF is
 * rebuilt block by block (GifSanitizer) and gets its first picture as a
 * second file, for people who prefer less motion.
 */
final readonly class EmojiImage
{
    /** Shown about 24 pixels high; kept larger for sharp screens and for looking closely. */
    public const int MAX_SIDE = 128;
    public const int MAX_BYTES = 1_048_576;
    /** An animation is sent as it is, to every reader of a message. */
    public const int MAX_ANIMATED_BYTES = 262_144;
    private const int MAX_PIXELS = 16_000_000;
    private const array TYPES = [IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF, IMAGETYPE_JPEG, IMAGETYPE_AVIF];

    private function __construct(
        public string $file,
        public string $still,
        public int $width,
        public int $height,
    ) {
    }

    /**
     * Reads the picture at $path and stores what is made of it.
     *
     * @throws EmojiException when it is no picture that can be used
     * @throws StorageException when the store cannot be reached
     */
    public static function store(string $path, LookFiles $files): self
    {
        $bytes = is_file($path) ? (int) filesize($path) : 0;
        if ($bytes < 1 || $bytes > self::MAX_BYTES) {
            throw new EmojiException($bytes < 1 ? 'emoji.not_an_image' : 'emoji.too_large', ['size' => intdiv(self::MAX_BYTES, 1024)]);
        }
        $info = @getimagesize($path);
        if ($info === false || !in_array($info[2], self::TYPES, true) || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw new EmojiException('emoji.not_an_image');
        }
        $image = Raster::read($path) ?? throw new EmojiException('emoji.not_an_image');
        if ($info[2] === IMAGETYPE_GIF && GifSanitizer::isAnimated($path)) {
            return self::animated((string) file_get_contents($path), $image, $info[0], $info[1], $files);
        }
        [$name, $width, $height] = self::still($image, $files);
        return new self($name, '', $width, $height);
    }

    private static function animated(string $gif, GdImage $first, int $width, int $height, LookFiles $files): self
    {
        if ($width > self::MAX_SIDE || $height > self::MAX_SIDE) {
            throw new EmojiException('emoji.animated_too_large', ['side' => self::MAX_SIDE]);
        }
        $clean = strlen($gif) <= self::MAX_ANIMATED_BYTES ? new GifSanitizer()->sanitize($gif) : null;
        if ($clean === null) {
            throw new EmojiException(strlen($gif) > self::MAX_ANIMATED_BYTES ? 'emoji.animated_too_heavy' : 'emoji.not_an_image', ['size' => intdiv(self::MAX_ANIMATED_BYTES, 1024)]);
        }
        $name = 'emoji-' . substr(hash('sha256', $clean), 0, 16) . '.gif';
        $files->keepContents($name, $clean);
        [$still] = self::still($first, $files);
        return new self($name, $still, $width, $height);
    }

    /** @return array{string, int, int} the file's name, its width and its height */
    private static function still(GdImage $image, LookFiles $files): array
    {
        $ratio = min(1, self::MAX_SIDE / max(imagesx($image), imagesy($image)));
        $picture = Raster::scaled($image, (int) round(imagesx($image) * $ratio), (int) round(imagesy($image) * $ratio));

        $temporary = LookFiles::temporary();
        try {
            // Lossless: small pictures with hard edges and few colours suffer most from compression.
            if (!imagewebp($picture, $temporary, IMG_WEBP_LOSSLESS)) {
                throw new EmojiException('emoji.not_an_image');
            }
            $name = 'emoji-' . substr((string) hash_file('sha256', $temporary), 0, 16) . '.webp';
            $files->keep($name, $temporary);
        } finally {
            @unlink($temporary);
        }
        return [$name, imagesx($picture), imagesy($picture)];
    }

    /** @return list<string> */
    public function files(): array
    {
        return $this->still !== '' ? [$this->file, $this->still] : [$this->file];
    }
}
