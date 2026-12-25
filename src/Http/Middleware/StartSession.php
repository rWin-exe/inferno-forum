<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\EarlyPost\EarlyPosts;
use Inferno\Http\Cookie;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\RedirectResponse;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Config;
use Inferno\Kernel\Container;
use Inferno\Security\CsrfGuard;
use Inferno\Session\Session;
use Inferno\Session\SessionStore;
use Inferno\Support\Value;
use Inferno\View\Engine;
use Override;

final readonly class StartSession implements Middleware
{
    public function __construct(
        private SessionStore $store,
        private CsrfGuard $csrf,
        private Container $container,
        private Engine $view,
        private Config $config,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        if ($request->isApi()) {
            // The API is stateless: a throwaway session, no cookies, nothing stored.
            $session = Session::start();
            $this->container->instance(Session::class, $session);
            return $next->handle($request->withAttribute('session', $session));
        }
        if ($request->isEmbedded()) {
            // The same inside other websites, which may say in which language they are written.
            $session = Session::start();
            $session->set('locale', $request->string('language'));
            $this->container->instance(Session::class, $session);
            return $next->handle($request->withAttribute('session', $session));
        }
        $secure = $request->isSecure();
        $cookieName = Cookie::nameFor($request, SessionStore::COOKIE);
        $token = $request->cookie($cookieName);

        $session = ($token !== null ? $this->store->load($token) : null) ?? Session::start();
        $this->container->instance(Session::class, $session);

        $this->csrf->initialize($request);
        $this->view->setCsrfToken($this->csrf->token());

        $response = $next->handle($request->withAttribute('session', $session));
        if ($response instanceof RedirectResponse && $request->isSafeMethod()) {
            // An address that only leads to another page, such as a permalink, shows no message: it waits for that page.
            $session->reflash();
        }

        $minutes = match (true) {
            $session->userId() > 0 => Value::int($this->config->get('security.session.lifetime_minutes'), 1440),
            // Only this session leads to what a guest has written: it lasts as long as the text does.
            $session->has(EarlyPosts::SESSION) => EarlyPosts::KEEP_HOURS * 60,
            default => Value::int($this->config->get('security.session.guest_lifetime_minutes'), 120),
        };

        $stored = $this->store->save($session, 60 * $minutes, $request->ip(), $request->userAgent());
        if ($stored && ($session->isNew || $session->regenerated)) {
            $response->withCookie(new Cookie($cookieName, $session->token, 0, secure: $secure));
        } elseif (!$stored && $token !== null) {
            $response->withCookie(Cookie::forget($cookieName, $secure));
        }

        $csrfCookie = $this->csrf->pendingCookie();
        if ($csrfCookie !== null) {
            $response->withCookie($csrfCookie);
        }
        return $response;
    }
}
