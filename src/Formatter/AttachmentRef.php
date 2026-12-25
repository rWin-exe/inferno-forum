<?php

declare(strict_types=1);

namespace Inferno\Formatter;

/**
 * An attachment as the formatter needs it for [attach=N] embeds.
 */
final readonly class AttachmentRef
{
    public function __construct(
        public int $id,
        public string $url,
        public string $thumbnailUrl,
        public string $filename,
        public bool $isImage,
        public int $width = 0,
        public int $height = 0,
        /** An animated GIF: thumbnailUrl is its still, url the animation. */
        public bool $animated = false,
    ) {
    }
}
