<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Auth\Visitor;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\RedirectResponse;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Translator;
use Inferno\Legal\LegalService;
use Inferno\Routing\Router;
use Override;

/**
 * Members who have not accepted the current terms or privacy policy are
 * asked to before they continue. Reading the documents, signing out and
 * deleting the account (the alternative to accepting) always work.
 */
final readonly class LegalAcceptance implements Middleware
{
    private const array EXEMPT = [
        'legal.terms', 'legal.privacy', 'legal.accept', 'legal.accept.submit', 'logout',
        'account.privacy', 'account.export', 'account.delete', 'account.delete.cancel',
        'language.set', 'theme.set', 'account.verify-email', 'account.resend-verification', 'email.unsubscribe', 'email.unsubscribe.submit',
        'manifest', 'service-worker', 'offline', 'push.renew', 'push.remove',
    ];

    public function __construct(
        private Visitor $visitor,
        private LegalService $legal,
        private Router $router,
        private Translator $translator,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $user = $this->visitor->user;
        $route = $request->routeName();
        if ($user === null || in_array($route, self::EXEMPT, true) || str_starts_with($route, 'asset.') || $this->legal->pendingFor($user) === []) {
            return $next->handle($request);
        }
        // An API key acts as its member, who has to accept the current terms in the browser first.
        if ($request->wantsJson() || $request->isApi()) {
            throw new ForbiddenException($this->translator->get('legal.accept_first'), code: 'terms_not_accepted');
        }
        // After accepting, a page comes back to itself; a form submission starts over from its page.
        return new RedirectResponse($this->router->url('legal.accept', [], ['return' => $request->isSafeMethod() ? $request->target() : null]));
    }
}
