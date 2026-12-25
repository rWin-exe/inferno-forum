<?php

declare(strict_types=1);

namespace Inferno\Security;

use Inferno\Http\Cookie;
use Inferno\Http\Request;
use Inferno\Http\SameSite;
use Inferno\Support\Token;

/**
 * Signed double-submit CSRF protection (OWASP "signed double-submit cookie").
 *
 * A random secret lives in an HttpOnly, SameSite=Lax cookie ("__Host-"
 * prefixed over HTTPS so sibling subdomains cannot overwrite it). Forms and
 * fetch() calls submit MAC(secret); the server recomputes and compares in
 * constant time. No server-side state is needed, so guests browsing the
 * board never cause session writes. The secret rotates on login/logout.
 */
final class CsrfGuard
{
    private const string COOKIE = 'inferno_csrf';

    private ?string $secret = null;
    private bool $changed = false;
    private bool $secure = false;
    private string $cookieName = self::COOKIE;

    public function __construct(private readonly Keyring $keyring)
    {
    }

    public function cookieName(): string
    {
        return $this->cookieName;
    }

    public function initialize(Request $request): void
    {
        $this->secure = $request->isSecure();
        $this->cookieName = Cookie::nameFor($request, self::COOKIE);
        $value = $request->cookie($this->cookieName);
        $this->secret = $value !== null && preg_match('/^[A-Za-z0-9_-]{43}$/', $value) === 1 ? $value : null;
        $this->changed = false;
    }

    public function token(): string
    {
        if ($this->secret === null) {
            $this->secret = Token::generate();
            $this->changed = true;
        }
        return sodium_bin2base64($this->keyring->mac('csrf', $this->secret), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public function validate(?string $submitted): bool
    {
        if ($this->secret === null || $this->changed || $submitted === null || $submitted === '') {
            return false;
        }
        $expected = sodium_bin2base64($this->keyring->mac('csrf', $this->secret), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        return hash_equals($expected, $submitted);
    }

    /** New secret, invalidating tokens rendered before a privilege change. */
    public function rotate(): void
    {
        $this->secret = Token::generate();
        $this->changed = true;
    }

    public function pendingCookie(): ?Cookie
    {
        if (!$this->changed || $this->secret === null) {
            return null;
        }
        return new Cookie(
            name: $this->cookieName,
            value: $this->secret,
            expires: time() + 365 * 86400,
            secure: $this->secure,
            httpOnly: true,
            sameSite: SameSite::Lax,
        );
    }
}
