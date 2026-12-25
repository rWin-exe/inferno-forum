<?php

declare(strict_types=1);

namespace Inferno\Http;

/**
 * Outgoing cookie. Defaults are deliberately strict: HttpOnly, SameSite=Lax,
 * path=/. The board's own cookies are named by nameFor().
 */
final readonly class Cookie
{
    public function __construct(
        public string $name,
        public string $value,
        public int $expires = 0,
        public string $path = '/',
        public string $domain = '',
        public bool $secure = false,
        public bool $httpOnly = true,
        public SameSite $sameSite = SameSite::Lax,
    ) {
    }

    /**
     * The full name of one of the board's cookies: over HTTPS it is bound to
     * this host ("__Host-"), and for a board in a directory of a website also
     * to that directory, as another board may be in the one beside it.
     */
    public static function nameFor(Request $request, string $name): string
    {
        return ($request->isSecure() ? '__Host-' : '') . $name . ($request->directory === '' ? '' : '_' . hash('xxh32', $request->directory));
    }

    public static function forget(string $name, bool $secure = false, string $path = '/'): self
    {
        return new self($name, '', 1, $path, '', $secure);
    }

    public function send(): void
    {
        setcookie($this->name, $this->value, [
            'expires' => $this->expires,
            'path' => $this->path,
            'domain' => $this->domain,
            'secure' => $this->secure,
            'httponly' => $this->httpOnly,
            'samesite' => $this->sameSite->value,
        ]);
    }
}
