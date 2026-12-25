<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Http\Exception\NotFoundException;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\RedirectResponse;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Import\OldAddresses;
use Inferno\Kernel\Container;
use Inferno\Routing\RouteMatch;
use Inferno\Routing\Router;
use Inferno\View\Engine;
use Override;

final readonly class MatchRoute implements Middleware
{
    public function __construct(
        private Router $router,
        private Engine $view,
        private Container $container,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $path = $request->path();
        try {
            $match = $this->router->match($request->method, $path);
        } catch (NotFoundException $e) {
            // Canonicalise trailing slashes for GET requests.
            if ($path !== '/' && str_ends_with($path, '/') && $request->isSafeMethod()) {
                $trimmed = rtrim($path, '/');
                try {
                    $this->router->match($request->method, $trimmed);
                    $query = $request->uri->getQuery();
                    return new RedirectResponse($request->directory . $trimmed . ($query ? '?' . $query : ''), 301);
                } catch (NotFoundException) {
                }
            }
            // An address of a forum that was imported may be one no route describes.
            if (!$request->isSafeMethod() || $this->container->get(OldAddresses::class)->find($path) === null) {
                throw $e;
            }
            $match = $this->router->named('legacy.address', ['address' => $path]);
        }

        $this->view->share('routeName', $match->name ?? '');
        // Which page of the board's own, or which tab, for the menu to mark its link.
        $slug = $match->name === 'page' ? ($match->parameters['slug'] ?? null) : null;
        $this->view->share('routeVariant', is_string($slug) ? $slug : $request->string('tab'));
        // For the middleware further out that cannot see this request's attributes (CacheGuestPages).
        $this->container->instance(RouteMatch::class, $match);
        return $next->handle($request->withAttributes(['_route_match' => $match, '_route' => $match->name]));
    }
}
