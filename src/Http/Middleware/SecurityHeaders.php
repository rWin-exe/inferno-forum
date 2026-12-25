<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Config;
use Inferno\Media\EmbedSites;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Token;
use Inferno\Support\Value;
use Inferno\View\Engine;
use Inferno\Website\PageAddress;
use Inferno\Website\Websites;
use Override;

/**
 * Strict security headers, including a nonce-based Content Security Policy
 * with Trusted Types: no inline script or style can run unless the server
 * rendered it with this request's nonce, and DOM XSS sinks only accept
 * values produced by the application's audited Trusted Types policy.
 */
final readonly class SecurityHeaders implements Middleware
{
    public function __construct(
        private Engine $view,
        private Config $config,
        private Settings $settings,
        private EmbedSites $sites,
        private Websites $websites,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $nonce = Token::generate(18);
        $this->view->setNonce($nonce);

        $response = $next->handle($request);
        $headers = $response->headers;

        // Only the comments on a page may stand in a frame, and only on the website the page belongs to.
        $around = $request->isEmbedded() ? $this->websiteAround($request) : [];
        if (!$headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', $this->policy($nonce, $request->isSecure(), $around));
        }
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        if ($around === []) {
            // It knows no exceptions for single websites; browsers that follow frame-ancestors ignore it.
            $headers->set('X-Frame-Options', 'DENY');
        }
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('Cross-Origin-Resource-Policy', $request->isEmbedded() ? 'cross-origin' : 'same-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
        if ($request->isSecure() && $this->config->get('security.hsts', true)) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        if (!$headers->has('Cache-Control')) {
            // Pages contain per-visitor data (CSRF token, alerts): never store in shared caches.
            // Account and administration pages can show secrets (recovery codes, an authenticator
            // key, a new API key): not even the browser keeps them on disk or in its history.
            $headers->set('Cache-Control', self::isSensitive($request->path()) ? 'private, no-store' : 'private, no-cache');
        }
        $headers->set('Vary', 'Cookie, Accept, Accept-Language');
        return $response;
    }

    /** Pages that can show secrets or what only the member and the team should see. */
    private static function isSensitive(string $path): bool
    {
        return preg_match('~^/(account|admin|login|password|register|auth)(/|$)~', $path) === 1;
    }

    /** @return list<string> the addresses of the website whose page the frame is for */
    private function websiteAround(Request $request): array
    {
        $address = PageAddress::of($request->string('url'));
        return $address !== null ? $this->websites->of($address)->origins ?? [] : [];
    }

    /** @param list<string> $around the websites that may show the page in a frame */
    private function policy(string $nonce, bool $secure, array $around): string
    {
        $directives = [
            'default-src' => ["'self'"],
            'script-src' => ["'nonce-{$nonce}'", "'strict-dynamic'"],
            'style-src' => ["'self'"],
            // Images from other sites come through the board's image proxy, unless readers load them themselves after agreeing.
            'img-src' => $this->settings->string(Setting::ExternalImages) === 'consent' ? ["'self'", 'https:', 'data:', 'blob:'] : ["'self'", 'data:', 'blob:'],
            'media-src' => ["'self'", 'https:'],
            'font-src' => ["'self'"],
            'connect-src' => ["'self'"],
            // Media players, only from the sites the board offers, and only once a visitor agrees.
            'frame-src' => $this->sites->frameSources() ?: ["'none'"],
            'object-src' => ["'none'"],
            'base-uri' => ["'none'"],
            'form-action' => ["'self'"],
            'frame-ancestors' => $around ?: ["'none'"],
            'manifest-src' => ["'self'"],
            'worker-src' => ["'self'"],
            'require-trusted-types-for' => ["'script'"],
            'trusted-types' => ['inferno'],
        ];
        foreach (Value::map($this->config->get('security.csp_extra')) as $directive => $sources) {
            $directives[$directive] = [...($directives[$directive] ?? []), ...Value::strings(is_array($sources) ? $sources : [$sources])];
        }

        $policy = [];
        foreach ($directives as $directive => $sources) {
            $policy[] = $directive . ' ' . implode(' ', array_unique($sources));
        }
        if ($secure) {
            $policy[] = 'upgrade-insecure-requests';
        }
        return implode('; ', $policy);
    }
}
