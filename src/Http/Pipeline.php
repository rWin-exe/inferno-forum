<?php

declare(strict_types=1);

namespace Inferno\Http;

use Inferno\Kernel\Container;
use Override;

/**
 * Runs a request through an ordered middleware stack, then the final handler.
 * Middleware entries are class names resolved lazily through the container,
 * so middleware that short-circuits never forces construction of later ones.
 */
final class Pipeline implements Handler
{
    /**
     * @param list<class-string<Middleware>|Middleware> $middleware
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $middleware,
        private readonly Handler $destination,
        private readonly int $index = 0,
    ) {
    }

    #[Override]
    public function handle(Request $request): Response
    {
        $entry = $this->middleware[$this->index] ?? null;
        if ($entry === null) {
            return $this->destination->handle($request);
        }

        $middleware = $entry instanceof Middleware ? $entry : $this->container->get($entry);

        return $middleware->process(
            $request,
            new self($this->container, $this->middleware, $this->destination, $this->index + 1),
        );
    }
}
