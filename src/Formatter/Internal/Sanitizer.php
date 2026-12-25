<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

/**
 * Normalises raw message source before parsing.
 *
 * @internal
 */
final class Sanitizer
{
    public const int MAX_BYTES = 500_000;

    /**
     * Valid UTF-8, "\n" line endings, at most MAX_BYTES, and no C0/C1 control
     * characters (except tab and newline), bidi embedding/override/isolate
     * controls (which can leak out of the message and reorder page text) or
     * byte-order marks.
     */
    public static function clean(string $source): string
    {
        if (strlen($source) > self::MAX_BYTES) {
            $source = substr($source, 0, self::MAX_BYTES);
        }
        if (!mb_check_encoding($source, 'UTF-8')) {
            $source = mb_scrub($source, 'UTF-8');
        }
        $source = str_replace(["\r\n", "\r"], "\n", $source);

        // Byte-level patterns are exact here because the input is valid UTF-8.
        return preg_replace(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xAA-\xAE]|\xE2\x81[\xA6-\xA9]|\xEF\xBB\xBF/',
            '',
            $source,
        ) ?? '';
    }
}
