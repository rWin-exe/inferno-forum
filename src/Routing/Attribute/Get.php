<?php

declare(strict_types=1);

namespace Inferno\Routing\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Get extends Route
{
    /** @param list<class-string<\Inferno\Http\Middleware>> $middleware */
    public function __construct(string $path, ?string $name = null, array $middleware = [])
    {
        parent::__construct($path, ['GET', 'HEAD'], $name, $middleware);
    }
}
