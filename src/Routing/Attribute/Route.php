<?php

declare(strict_types=1);

namespace Inferno\Routing\Attribute;

use Attribute;

/**
 * Declares an HTTP route on a controller action.
 *
 * Path syntax: literal segments, typed parameters `{name:type}` (types: int,
 * slug, token, alpha, any; untyped matches one segment) and one optional
 * trailing part in brackets, e.g. `/threads/{id:int}[/{slug:slug}]`.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class Route
{
    /** @var list<string> */
    public array $methods;

    /**
     * @param list<string>|string $methods
     * @param list<class-string<\Inferno\Http\Middleware>> $middleware
     */
    public function __construct(
        public string $path,
        array|string $methods = ['GET', 'HEAD'],
        public ?string $name = null,
        public array $middleware = [],
        public bool $csrf = true,
    ) {
        $this->methods = array_map(strtoupper(...), (array) $methods);
    }
}
