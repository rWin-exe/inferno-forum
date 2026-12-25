<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Cache\GuestPageCache;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Application;
use Inferno\Kernel\Container;
use Inferno\Member\ActivityRecorder;
use Inferno\Notice\NoticeService;
use Inferno\Routing\RouteMatch;
use Inferno\Security\CsrfGuard;
use Inferno\View\Engine;
use Override;

/**
 * Answers guests from the page cache, and keeps pages for it (see
 * GuestPageCache). It sits right inside SecurityHeaders, so a kept page
 * skips sessions, routing, database and rendering, yet gets this request's
 * script nonce in its policy and in the page.
 */
final readonly class CacheGuestPages implements Middleware
{
    public function __construct(
        private GuestPageCache $pages,
        private CsrfGuard $csrf,
        private Engine $view,
        private Container $container,
        private Application $app,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $key = $this->pages->keyFor($request);
        if ($key === null) {
            return $next->handle($request);
        }
        $page = $this->pages->get($key);
        if ($page !== null) {
            return $this->serve($request, $page);
        }

        $response = $next->handle($request);
        $match = $this->container->resolved(RouteMatch::class) ? $this->container->get(RouteMatch::class) : null;
        if ($match instanceof RouteMatch && $match->guestCache && $this->pages->accepts($response, [$this->csrf->cookieName()])) {
            // A notice that starts or ends soon changes the page then, not a whole lifetime later.
            $expiresBy = $this->container->get(NoticeService::class)->nextChangeForGuests();
            $this->pages->put($key, $response, $this->view->nonce(), $this->view->csrfToken(), (string) $match->name, array_filter($match->parameters, is_int(...)), $expiresBy);
            $response->headers->set('X-Inferno-Cache', 'miss');
        }
        return $response;
    }

    /**
     * @param array{body: string, nonce: string, csrf: string, headers: array<string, list<string>>, route: string, params: array<string, int>} $page
     */
    private function serve(Request $request, array $page): Response
    {
        // The guest's own form token (a new one, with its cookie, on a first visit) and this request's nonce.
        $this->csrf->initialize($request);
        $body = str_replace([$page['nonce'], $page['csrf']], [$this->view->nonce(), $this->csrf->token()], $page['body']);
        $response = new Response($body);
        foreach ($page['headers'] as $name => $values) {
            $response->headers->set($name, $values);
        }
        $response->headers->set('X-Inferno-Cache', 'hit');
        $cookie = $this->csrf->pendingCookie();
        if ($cookie !== null) {
            $response->withCookie($cookie);
        }

        // What a page view records besides the page, after the response has gone out.
        if ($request->method === 'GET') {
            $this->app->defer(function () use ($request, $page): void {
                $this->container->get(ActivityRecorder::class)->guest($request, $page['route'], $page['params']);
                if ($page['route'] === 'thread' && isset($page['params']['id'])) {
                    $this->container->get(ThreadRepository::class)->incrementViews($page['params']['id']);
                }
            });
        }
        return $response;
    }
}
