<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Auth\Visitor;
use Inferno\Http\Exception\LoginRequiredException;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Override;

final readonly class RequireMember implements Middleware
{
    public function __construct(private Visitor $visitor)
    {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        if ($this->visitor->isGuest) {
            throw new LoginRequiredException();
        }
        return $next->handle($request);
    }
}
