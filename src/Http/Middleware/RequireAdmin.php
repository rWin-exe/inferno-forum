<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Auth\Visitor;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\ContentTranslations;
use Inferno\Permission\Permission;
use Override;

/**
 * The Admin control panel: for members with access to it who confirmed
 * recently that it is them (see RecentConfirmation).
 */
final readonly class RequireAdmin implements Middleware
{
    public function __construct(
        private Visitor $visitor,
        private RequireRecentConfirmation $confirmation,
        private ContentTranslations $translations,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $this->visitor->authorize(Permission::AdminAccess);
        // Its pages edit, compare and log what is saved, not its translations.
        return $this->translations->originals(fn (): Response => $this->confirmation->process($request, $next));
    }
}
