<?php

declare(strict_types=1);

namespace Inferno\Http;

use Inferno\Kernel\Container;

final class HttpKernel
{
    /**
     * @param list<class-string<Middleware>> $middleware
     */
    public function __construct(
        private readonly Container $container,
        private readonly array $middleware,
    ) {
    }

    public function handle(Request $request): Response
    {
        $this->container->instance(Request::class, $request);
        $response = new Pipeline($this->container, $this->middleware, $this->container->get(RouteDispatcher::class))->handle($request);

        if ($request->method === 'HEAD') {
            $response->clearBody();
        }
        return $response;
    }
}
