<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Auth\RecentConfirmation;
use Inferno\Auth\Visitor;
use Inferno\Http\Exception\LoginRequiredException;
use Inferno\Http\Handler;
use Inferno\Http\JsonResponse;
use Inferno\Http\Middleware;
use Inferno\Http\RedirectResponse;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Router;
use Override;

use function Inferno\View\t;

/**
 * Lets a request through only when the member confirmed recently that it is
 * them (see RecentConfirmation), and extends that window. Otherwise a page
 * leads to the confirmation page and back; a form that was sent leads there
 * and back to the page it came from, to be sent again; a script gets 403
 * with the address of the confirmation page.
 */
final readonly class RequireRecentConfirmation implements Middleware
{
    public function __construct(
        private Visitor $visitor,
        private RecentConfirmation $confirmation,
        private Router $router,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        if ($this->visitor->isGuest) {
            throw new LoginRequiredException();
        }
        $session = $this->visitor->session;
        if ($this->confirmation->isFresh($session, $this->visitor->id)) {
            $this->confirmation->extend($session, $this->visitor->id);
            return $next->handle($request);
        }

        $sent = !$request->isMethod('GET');
        $return = $sent ? $this->sameSiteReferer($request) : $request->target();
        // A form that was sent is not saved: the page says so, and leads back to send it again.
        $url = $this->router->url('confirm', [], ['return' => $return, 'resend' => $sent ? 1 : null]);
        if ($request->wantsJson()) {
            return new JsonResponse(['error' => t('confirm.needed'), 'confirm' => $url], 403);
        }
        return new RedirectResponse($url);
    }

    /** The page a form was sent from, on this site, to go back to after confirming. */
    private function sameSiteReferer(Request $request): ?string
    {
        $referer = \Uri\Rfc3986\Uri::parse((string) $request->header('referer'));
        if ($referer === null || $referer->getHost() !== $request->uri->getHost() || $referer->getPort() !== $request->uri->getPort()) {
            return null;
        }
        $query = $referer->getQuery();
        return ($referer->getPath() ?: '/') . ($query !== null && $query !== '' ? '?' . $query : '');
    }
}
