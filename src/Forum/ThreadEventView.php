<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\View\SafeHtml;

/**
 * A thread event as one reader may see it.
 */
final readonly class ThreadEventView
{
    public function __construct(
        public int $id,
        public string $icon,
        public SafeHtml $text,
        public int $createdAt,
        /** The newest post on the board when it happened. */
        public int $postMark,
        public bool $scheduled,
        /** Shown before the first post, where it explains how the thread began. */
        public bool $atStart = false,
    ) {
    }
}
