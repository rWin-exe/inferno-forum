<?php

declare(strict_types=1);

namespace Inferno\Forum;

final readonly class ThreadPrefix
{
    public function __construct(
        public int $id,
        public string $title,
        public PrefixStyle $style,
        public int $displayOrder,
    ) {
    }
}
