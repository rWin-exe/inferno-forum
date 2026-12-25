<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Http\Exception\HttpException;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Translator;
use Inferno\Routing\RouteMatch;
use Inferno\Security\CsrfGuard;
use Inferno\Support\Ini;
use Override;

use function Inferno\View\bytes;

/**
 * Rejects state-changing requests that are cross-site (Fetch Metadata) or
 * lack a valid CSRF token (form field "_token" or header X-CSRF-Token).
 */
final readonly class VerifyCsrfToken implements Middleware
{
    public function __construct(
        private CsrfGuard $csrf,
        private Translator $translator,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $match = $request->attribute('_route_match');
        if ($request->isSafeMethod() || ($match instanceof RouteMatch && !$match->csrf)) {
            return $next->handle($request);
        }

        if ($request->header('sec-fetch-site') === 'cross-site') {
            throw new HttpException(403, $this->translator->get('errors.cross_site'), fixedCode: 'cross_site_request');
        }

        // PHP throws a request away that is larger than it reads, with the token in it. That is what to say then.
        if ($request->body === [] && $request->files === [] && (int) $request->header('content-length') > Ini::largestRequest()) {
            throw new HttpException(413, $this->translator->get('errors.too_large', ['max' => bytes(Ini::largestRequest())]));
        }

        $token = $request->body['_token'] ?? $request->header('x-csrf-token');
        if (!$this->csrf->validate(is_string($token) ? $token : null)) {
            throw new HttpException(419, $this->translator->get('errors.csrf'));
        }

        return $next->handle($request);
    }
}
