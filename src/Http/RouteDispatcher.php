<?php

declare(strict_types=1);

namespace Inferno\Http;

use Inferno\Kernel\Container;
use Inferno\Routing\RouteMatch;
use Override;

/**
 * Final handler: runs route-specific middleware, then the controller action.
 * Expects the MatchRoute middleware to have stored the RouteMatch.
 */
final class RouteDispatcher implements Handler
{
    public function __construct(private readonly Container $container)
    {
    }

    #[Override]
    public function handle(Request $request): Response
    {
        $match = $request->attribute('_route_match');
        if (!$match instanceof RouteMatch) {
            throw new \LogicException('Request reached the dispatcher without a matched route.');
        }

        $controller = new readonly class($this->container, $match) implements Handler {
            public function __construct(private Container $container, private RouteMatch $match)
            {
            }

            #[Override]
            public function handle(Request $request): Response
            {
                $this->container->instance(Request::class, $request);
                [$class, $method] = $this->match->handler;
                $result = $this->container->call($this->container->get($class), $method, [
                    ...$this->match->parameters,
                    'request' => $request,
                    Request::class => $request,
                ]);

                return match (true) {
                    $result instanceof Response => $result,
                    is_string($result) => new Response($result),
                    is_array($result) => new JsonResponse($result),
                    default => throw new \LogicException("{$class}::{$method}() returned an unsupported value."),
                };
            }
        };

        return $match->middleware === []
            ? $controller->handle($request)
            : new Pipeline($this->container, $match->middleware, $controller)->handle($request);
    }
}
