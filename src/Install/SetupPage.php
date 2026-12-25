<?php

declare(strict_types=1);

namespace Inferno\Install;

use Inferno\Http\Cookie;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Http\SameSite;

/**
 * What the installer's and the updater's pages share. Both answer instead
 * of the board, before any of its middleware, so they bring their own
 * language choice, form token and response headers.
 */
final class SetupPage
{
    private const string CSRF_COOKIE = 'inferno_setup';

    /** German for browsers that prefer it, English otherwise. */
    public static function locale(Request $request): string
    {
        $accept = strtolower($request->header('accept-language') ?? '');
        return preg_match('/^\s*de\b/', $accept) === 1 ? 'de' : 'en';
    }

    /** The visitor's form token, or a new one (sent back with respond()). */
    public static function csrf(Request $request): string
    {
        $csrf = $request->cookie(self::CSRF_COOKIE);
        return is_string($csrf) && preg_match('/^[a-f0-9]{32}$/', $csrf) === 1 ? $csrf : bin2hex(random_bytes(16));
    }

    public static function validCsrf(Request $request, string $csrf): bool
    {
        return hash_equals($csrf, $request->string('_token'));
    }

    /**
     * @param array<string, string> $headers
     * @param bool $script whether the page may run the board's own scripts
     */
    public static function respond(string $html, string $csrf, Request $request, int $status = 200, array $headers = [], bool $script = false): Response
    {
        $response = new Response($html, $status, [
            // A strict policy of their own: the board's stylesheet only, and no scripts but for the installer's one.
            'Content-Security-Policy' => "default-src 'self'; script-src " . ($script ? "'self'" : "'none'") . "; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
            ...$headers,
        ]);
        return $response->withCookie(new Cookie(self::CSRF_COOKIE, $csrf, 0, secure: $request->isSecure(), httpOnly: true, sameSite: SameSite::Strict));
    }
}
