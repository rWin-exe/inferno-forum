<?php

declare(strict_types=1);

namespace Inferno\System;

/**
 * One line of the system status: what was checked, how it stands, and how
 * to put it right.
 */
final readonly class Check
{
    public function __construct(
        public string $label,
        public CheckState $state,
        public string $detail,
        public string $hint = '',
    ) {
    }
}
