<?php

declare(strict_types=1);

namespace Inferno\Kernel\Attribute;

use Attribute;

/**
 * Injects a configuration value (dot notation) into a constructor parameter.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class FromConfig
{
    public function __construct(public string $key)
    {
    }
}
