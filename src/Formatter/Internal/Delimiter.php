<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

/**
 * Entry of the emphasis delimiter stack (*, _, ~~, ||).
 *
 * @internal
 */
final class Delimiter
{
    public ?Delimiter $previous = null;
    public ?Delimiter $next = null;

    public function __construct(
        public readonly Node $node,
        public readonly string $char,
        public int $count,
        public readonly int $originalCount,
        public readonly bool $canOpen,
        public readonly bool $canClose,
    ) {
    }
}
