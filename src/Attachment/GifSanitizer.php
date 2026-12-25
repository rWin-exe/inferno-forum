<?php

declare(strict_types=1);

namespace Inferno\Attachment;

/**
 * Rewrites a GIF keeping only what is needed to display it.
 *
 * Re-encoding with GD would flatten animations, so GIFs are rebuilt block by
 * block instead: image data, colour tables, frame timing (graphic control
 * extensions) and the looping block are kept; comments, plain-text blocks,
 * other application blocks (XMP metadata, …) and anything after the
 * trailer are dropped. Malformed files are rejected, and so are files that
 * would take a browser too much to decode: a small file can hold thousands
 * of frames, each as large as the whole picture.
 */
final class GifSanitizer
{
    private const array LOOP_APPLICATIONS = ['NETSCAPE2.0', 'ANIMEXTS1.0'];
    public const int MAX_FRAMES = 300;
    /** All frames together, in pixels. */
    public const int MAX_TOTAL_PIXELS = 100_000_000;

    /** Images (frames) in the GIF last sanitized; more than one means it is animated. */
    public private(set) int $frames = 0;

    private string $data = '';
    private int $offset = 0;

    /** @return string|null the cleaned GIF, or null if the input is not a well-formed GIF */
    public function sanitize(string $gif): ?string
    {
        $this->data = $gif;
        $this->offset = 0;
        $this->frames = 0;
        try {
            return $this->rebuild();
        } catch (\UnexpectedValueException) {
            return null;
        } finally {
            $this->data = '';
        }
    }

    /**
     * Whether a stored GIF has more than one image. Reads block headers only
     * and stops at the second image, so even large files cost a few reads.
     */
    public static function isAnimated(string $path): bool
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            return false;
        }
        try {
            $head = (string) fread($file, 13);
            if (strlen($head) !== 13 || !in_array(substr($head, 0, 6), ['GIF87a', 'GIF89a'], true)) {
                return false;
            }
            self::skipColorTable($file, ord($head[10]));
            $images = 0;
            while (($introducer = fgetc($file)) !== false) {
                if ($introducer === "\x2C") {
                    if (++$images > 1) {
                        return true;
                    }
                    $descriptor = (string) fread($file, 9);
                    if (strlen($descriptor) !== 9) {
                        return false;
                    }
                    self::skipColorTable($file, ord($descriptor[8]));
                    if (fgetc($file) === false || !self::skipSubBlocks($file)) { // LZW code size, then data
                        return false;
                    }
                } elseif ($introducer === "\x21") {
                    if (fgetc($file) === false || !self::skipSubBlocks($file)) { // label, then data
                        return false;
                    }
                } else {
                    return false; // trailer or garbage
                }
            }
            return false;
        } finally {
            fclose($file);
        }
    }

    /** @param resource $file */
    private static function skipColorTable($file, int $packed): void
    {
        if (($packed & 0x80) !== 0) {
            fseek($file, 3 * (2 << ($packed & 0x07)), SEEK_CUR);
        }
    }

    /** @param resource $file */
    private static function skipSubBlocks($file): bool
    {
        while (($size = fgetc($file)) !== false) {
            if ($size === "\0") {
                return true;
            }
            if (fseek($file, ord($size), SEEK_CUR) !== 0) {
                return false;
            }
        }
        return false;
    }

    private function rebuild(): string
    {
        $header = $this->read(6);
        if ($header !== 'GIF87a' && $header !== 'GIF89a') {
            throw new \UnexpectedValueException('Not a GIF.');
        }
        $screen = $this->read(7);
        $out = $header . $screen . $this->colorTable(ord($screen[4]));

        $images = 0;
        $pixels = 0;
        while (true) {
            $introducer = $this->read(1);
            if ($introducer === "\x3B") {
                if ($images === 0) {
                    throw new \UnexpectedValueException('GIF without image data.');
                }
                $this->frames = $images;
                return $out . "\x3B"; // trailing bytes are discarded
            }
            if ($introducer === "\x2C") {
                $descriptor = $this->read(9);
                $pixels += (ord($descriptor[4]) | ord($descriptor[5]) << 8) * (ord($descriptor[6]) | ord($descriptor[7]) << 8);
                if (++$images > self::MAX_FRAMES || $pixels > self::MAX_TOTAL_PIXELS) {
                    throw new \UnexpectedValueException('Too much to decode.');
                }
                $out .= "\x2C" . $descriptor . $this->colorTable(ord($descriptor[8])) . $this->read(1) . $this->subBlocks();
                continue;
            }
            if ($introducer !== "\x21") {
                throw new \UnexpectedValueException('Unknown GIF block.');
            }

            $label = $this->read(1);
            if ($label === "\xF9") {
                $out .= "\x21\xF9" . $this->subBlocks(); // graphic control: frame delay, transparency
            } elseif ($label === "\xFF") {
                $blocks = $this->subBlocks();
                $identifier = substr($blocks, 1, 11);
                if (in_array($identifier, self::LOOP_APPLICATIONS, true)) {
                    $out .= "\x21\xFF" . $blocks;
                }
            } else {
                $this->subBlocks(); // comment (0xFE), plain text (0x01) or unknown: dropped
            }
        }
    }

    private function colorTable(int $packed): string
    {
        return ($packed & 0x80) !== 0 ? $this->read(3 * (2 << ($packed & 0x07))) : '';
    }

    /** Data sub-blocks including the zero-length terminator. */
    private function subBlocks(): string
    {
        $start = $this->offset;
        while (($size = ord($this->read(1))) !== 0) {
            $this->read($size);
        }
        return substr($this->data, $start, $this->offset - $start);
    }

    private function read(int $length): string
    {
        if ($length < 0 || $this->offset + $length > strlen($this->data)) {
            throw new \UnexpectedValueException('Truncated GIF.');
        }
        $bytes = substr($this->data, $this->offset, $length);
        $this->offset += $length;
        return $bytes;
    }
}
