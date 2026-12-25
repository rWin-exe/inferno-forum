<?php

declare(strict_types=1);

namespace Inferno\Routing\Attribute;

use Attribute;

/**
 * Applies a path prefix, name prefix and middleware to every route of a controller.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class RouteGroup
{
    /** @param list<class-string<\Inferno\Http\Middleware>> $middleware */
    public function __construct(
        public string $prefix = '',
        public string $name = '',
        public array $middleware = [],
    ) {
    }
}
