<?php

declare(strict_types=1);

namespace Inferno\Layout;

/** A link of a menu as a visitor sees it. */
final readonly class MenuLink
{
    /**
     * @param list<string> $routes the routes on which it is the current one; "route#variant" for one tab or page of a route
     */
    public function __construct(
        public string $url,
        public string $title,
        public string $icon,
        public array $routes = [],
        public bool $isExternal = false,
    ) {
    }
}
