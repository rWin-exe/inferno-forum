<?php

declare(strict_types=1);

namespace Inferno\Http;

/**
 * One range of bytes a client asked for with a Range header (RFC 9110,
 * section 14), so players can seek in a video and downloads can resume.
 * Only single ranges are served; a request for several gets the whole
 * file, which the standard allows.
 */
final readonly class ByteRange
{
    public int $length;

    private function __construct(
        public int $first,
        public int $last,
        public int $size,
    ) {
        $this->length = $last - $first + 1;
    }

    /**
     * The range to send: null for the whole file (no Range header, several
     * ranges, one this does not understand, or an If-Range that no longer
     * matches the file), false when the range starts past the end (416).
     */
    public static function fromRequest(?string $range, ?string $ifRange, string $etag, int $size): self|false|null
    {
        if ($range === null || preg_match('/^bytes=(\d{0,18})-(\d{0,18})$/', trim($range), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($ifRange !== null && trim($ifRange) !== $etag) {
            return null;
        }
        if ($m[1] === '') {
            // The last N bytes.
            $suffix = (int) $m[2];
            return $suffix === 0 || $size === 0 ? false : new self(max(0, $size - $suffix), $size - 1, $size);
        }
        $first = (int) $m[1];
        $last = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        if ($m[2] !== '' && (int) $m[2] < $first) {
            return null;
        }
        return $first >= $size ? false : new self($first, $last, $size);
    }

    public function contentRange(): string
    {
        return "bytes {$this->first}-{$this->last}/{$this->size}";
    }
}
