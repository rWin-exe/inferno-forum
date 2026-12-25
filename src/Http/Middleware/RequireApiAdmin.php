<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Api\ApiGuard;
use Inferno\Api\ApiScope;
use Inferno\Auth\Visitor;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\ContentTranslations;
use Inferno\Permission\Permission;
use Override;

/** What RequireAdmin is for the Admin control panel, for the administrative calls of the REST API. */
final readonly class RequireApiAdmin implements Middleware
{
    public function __construct(
        private Visitor $visitor,
        private ApiGuard $guard,
        private ContentTranslations $translations,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $this->guard->require($request, $this->visitor, ApiScope::Admin);
        $this->visitor->authorize(Permission::AdminAccess);
        // These calls change and show what is saved, not its translations.
        return $this->translations->originals(static fn (): Response => $next->handle($request));
    }
}
