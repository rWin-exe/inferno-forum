<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Extension\ExtensionRegistry;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;

/**
 * Starts the extensions that run, so their listeners and template hooks are
 * in place before the page is handled. It comes after the guest page cache:
 * a page served from there needs none of them.
 */
final readonly class BootExtensions implements Middleware
{
    public function __construct(private ExtensionRegistry $extensions)
    {
    }

    public function process(Request $request, Handler $next): Response
    {
        $this->extensions->boot();
        return $next->handle($request);
    }
}
