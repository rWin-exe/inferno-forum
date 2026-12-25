<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Http\Handler;
use Inferno\Http\JsonResponse;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Environment;
use Inferno\Support\Logger;
use Override;
use Throwable;

/**
 * Last line of defence: catches anything that escaped the themed error
 * pages (e.g. the database being unavailable) and returns a minimal,
 * dependency-free response. Details are only shown outside production.
 */
final readonly class ExceptionBoundary implements Middleware
{
    public function __construct(
        private Logger $logger,
        private Environment $environment,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        try {
            return $next->handle($request);
        } catch (Throwable $e) {
            $reference = bin2hex(random_bytes(4));
            $this->logger->critical(sprintf("Unhandled %s [%s]: %s", $e::class, $reference, $e->getMessage()), ['exception' => $e, 'url' => $request->target()]);

            if ($request->wantsJson()) {
                return new JsonResponse(['error' => 'An unexpected error occurred.', 'code' => 'server_error', 'reference' => $reference], 500);
            }
            return new Response($this->page($e, $reference), 500, ['Cache-Control' => 'no-store']);
        }
    }

    private function page(Throwable $e, string $reference): string
    {
        $details = '';
        if ($this->environment->exposesErrors()) {
            $chain = [];
            for ($ex = $e; $ex !== null; $ex = $ex->getPrevious()) {
                $chain[] = sprintf(
                    "<h2>%s</h2><p class=\"msg\">%s</p><p class=\"loc\">%s:%d</p><pre>%s</pre>",
                    htmlspecialchars($ex::class),
                    htmlspecialchars($ex->getMessage()),
                    htmlspecialchars($ex->getFile()),
                    $ex->getLine(),
                    htmlspecialchars($ex->getTraceAsString()),
                );
            }
            $details = implode('', $chain);
        }

        return <<<HTML
            <!doctype html>
            <html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Something went wrong</title>
            <style>body{font:16px/1.6 system-ui,sans-serif;max-width:60rem;margin:4rem auto;padding:0 1rem;color:#1d1d22;background:#faf9f7}
            h1{font-size:1.6rem}h2{font-size:1rem;margin-top:2rem;color:#b3261e}.msg{font-weight:600}.loc{color:#666;font-size:.9rem}
            pre{white-space:pre-wrap;font-size:.8rem;background:#fff;border:1px solid #ddd;padding:1rem;border-radius:8px;overflow:auto}
            @media (prefers-color-scheme:dark){body{background:#151417;color:#eee}pre{background:#1f1e22;border-color:#333}}</style></head>
            <body><h1>Something went wrong</h1><p>The error has been logged. Please try again in a moment.</p>
            <p>Reference: <code>{$reference}</code></p>{$details}</body></html>
            HTML;
    }
}
