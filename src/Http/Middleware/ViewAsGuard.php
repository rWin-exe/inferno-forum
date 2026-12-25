<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\HttpException;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Application;
use Override;

/**
 * Keeps looking at the board as a group or a guest read-only. Nothing but
 * stopping may be sent, and every page is made inside a transaction that is
 * rolled back, with the work it leaves for later dropped, so that what a
 * page view writes (read markers, view counts, who is online) does not stay
 * either.
 */
final readonly class ViewAsGuard implements Middleware
{
    public const string STOP_ROUTE = 'view-as.stop';

    public function __construct(
        private Visitor $visitor,
        private Connection $db,
        private Application $app,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        if ($this->visitor->viewingAs === null || $request->routeName() === self::STOP_ROUTE) {
            return $next->handle($request);
        }
        if (!$request->isSafeMethod()) {
            throw new HttpException(403, '', phrase: 'view_as.read_only', fixedCode: 'read_only');
        }
        $this->db->begin();
        try {
            return $next->handle($request);
        } finally {
            $this->db->rollBack();
            // Work a page leaves for after the response (counting a thread's views) would write outside the transaction.
            $this->app->forgetDeferred();
        }
    }
}
