<?php

declare(strict_types=1);

namespace Inferno\Routing;

/**
 * Result of a successful route match.
 */
final readonly class RouteMatch
{
    /**
     * @param array{0: class-string, 1: string} $handler
     * @param array<string, int|string|null> $parameters
     * @param list<class-string<\Inferno\Http\Middleware>> $middleware
     */
    public function __construct(
        public array $handler,
        public array $parameters,
        public ?string $name,
        public array $middleware,
        public bool $csrf,
        /** May be served to guests from the page cache (see CacheForGuests). */
        public bool $guestCache = false,
    ) {
    }
}
