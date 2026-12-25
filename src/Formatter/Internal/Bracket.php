<?php

declare(strict_types=1);

namespace Inferno\Formatter\Internal;

/**
 * Entry of the link/image opener stack ("[" or "![").
 *
 * @internal
 */
final class Bracket
{
    public bool $active = true;

    public function __construct(
        public readonly Node $node,
        public readonly bool $image,
        public readonly ?Delimiter $previousDelimiter,
        public readonly ?Bracket $previous,
        public readonly int $depth,
    ) {
    }
}
