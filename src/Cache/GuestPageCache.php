<?php

declare(strict_types=1);

namespace Inferno\Cache;

use Inferno\Auth\RememberTokens;
use Inferno\Http\Cookie;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Http\StreamResponse;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Kernel\Clock;
use Inferno\Session\SessionStore;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Files;
use Inferno\Support\Value;
use Inferno\View\Runtime;

/**
 * Finished pages for guests. Most of a board's visitors are not signed in,
 * search engines among them, and they all see the same pages. Pages whose
 * route allows it (CacheForGuests) are kept for a short time
 * (Setting::GuestCacheSeconds) and handed out again without routing,
 * database work or rendering. The form token and the script nonce, the only
 * parts that differ between guests, are put in afresh for every visitor
 * (CacheGuestPages).
 *
 * Only visitors without a session or "stay signed in" cookie are served from
 * here: members, and guests with something in their session (a chosen
 * language, a message after an action), get pages rendered for them. Changes
 * to settings and by administrators and moderators make every kept page
 * stale at once (GuestPageVersion); new posts reach guests within the
 * lifetime. Pages are plain files, so they cost neither database rows nor
 * OPcache memory.
 */
final readonly class GuestPageCache
{
    /** Larger pages are not worth keeping. */
    private const int MAX_BYTES = 2_000_000;

    public function __construct(
        private string $directory,
        private bool $enabled,
        private Settings $settings,
        private GuestPageVersion $version,
        private LocaleNegotiator $locales,
        private Clock $clock,
    ) {
    }

    /** Seconds a page is kept; 0 when the cache is off. */
    public function lifetime(): int
    {
        return $this->enabled ? $this->settings->int(Setting::GuestCacheSeconds) : 0;
    }

    /**
     * The key for a request that may be answered from the cache, or null.
     */
    public function keyFor(Request $request): ?string
    {
        if ($this->lifetime() === 0 || !in_array($request->method, ['GET', 'HEAD'], true) || $request->isApi()
            || $request->wantsJson() || $request->wantsFragment() || $request->header('authorization') !== null) {
            return null;
        }
        if ($request->cookie(Cookie::nameFor($request, SessionStore::COOKIE)) !== null || $request->cookie(Cookie::nameFor($request, RememberTokens::COOKIE)) !== null) {
            return null;
        }
        // Only canonical addresses and the page number vary a kept page. Anything else (sorting,
        // filters, made-up parameters, "/threads/007") is rendered as usual, so nobody can fill the
        // cache with variants of one address. The Host header, which a client chooses freely, is
        // left out for the same reason: pages link to the configured address anyway.
        $page = $request->query['page'] ?? null;
        $path = $request->path();
        if (array_diff(array_keys($request->query), ['page']) !== []
            || ($page !== null && (!is_string($page) || preg_match('/^[1-9][0-9]{0,5}$/', $page) !== 1))
            || preg_match('~//|/0[0-9]|%~', $path) === 1) {
            return null;
        }
        return hash('sha256', implode("\n", [
            $this->version->current(),
            $request->isSecure() ? 'https' : 'http',
            // Pages name the board's address, which may change.
            Runtime::address()->url(),
            $path,
            (string) $page,
            $this->locales->forGuest($request),
        ]));
    }

    /**
     * @return array{body: string, nonce: string, csrf: string, headers: array<string, list<string>>, route: string, params: array<string, int>}|null
     */
    public function get(string $key): ?array
    {
        $raw = @file_get_contents($this->path($key));
        $newline = $raw === false ? false : strpos($raw, "\n");
        if ($raw === false || $newline === false) {
            return null;
        }
        $meta = Value::map(json_decode(substr($raw, 0, $newline), true));
        if (Value::int($meta['expires'] ?? null) <= $this->clock->timestamp()) {
            return null;
        }
        $headers = [];
        foreach (Value::map($meta['headers'] ?? null) as $name => $values) {
            $headers[$name] = Value::strings($values);
        }
        return [
            'body' => substr($raw, $newline + 1),
            'nonce' => Value::string($meta['nonce'] ?? null),
            'csrf' => Value::string($meta['csrf'] ?? null),
            'headers' => $headers,
            'route' => Value::string($meta['route'] ?? null),
            'params' => Value::namedInts($meta['params'] ?? null),
        ];
    }

    /**
     * Whether a response may be kept for other guests.
     *
     * @param list<string> $allowedCookies the only cookies it may set (the form token's)
     */
    public function accepts(Response $response, array $allowedCookies): bool
    {
        if ($response->status !== 200 || $response instanceof StreamResponse || strlen($response->content) > self::MAX_BYTES
            || !str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')
            || str_contains(strtolower((string) $response->headers->get('Cache-Control')), 'no-store')) {
            return false;
        }
        // Any other cookie means the response was made for this visitor alone.
        return array_diff(array_keys($response->cookies), $allowedCookies) === [];
    }

    /**
     * @param string $nonce the script nonce in the page, replaced for each visitor
     * @param string $csrf the form token in the page, replaced for each visitor
     * @param array<string, int> $params the route's numeric parameters, for what a view still records
     * @param int $expiresBy a time by which the page changes on its own (a notice starts or ends), or 0
     */
    public function put(string $key, Response $response, string $nonce, string $csrf, string $route, array $params, int $expiresBy = 0): void
    {
        $now = $this->clock->timestamp();
        $meta = json_encode([
            'expires' => $expiresBy > $now ? min($now + $this->lifetime(), $expiresBy) : $now + $this->lifetime(),
            'nonce' => $nonce,
            'csrf' => $csrf,
            'headers' => $response->headers->all(),
            'route' => $route,
            'params' => $params,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $file = $this->path($key);
        if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0o775, true) && !is_dir(dirname($file))) {
            return;
        }
        // Written aside and renamed, so a reader never sees half a page.
        $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, $meta . "\n" . $response->content) === false || !@rename($temp, $file)) {
            @unlink($temp);
        }
    }

    /**
     * Deletes kept pages that have outlived the lifetime (cron).
     *
     * @return int the number of pages deleted
     */
    public function prune(): int
    {
        if (!is_dir($this->directory)) {
            return 0;
        }
        // A page is written once, so its age tells whether it is past any lifetime it could have had.
        $cutoff = $this->clock->timestamp() - max($this->settings->int(Setting::GuestCacheSeconds), 60);
        $deleted = 0;
        foreach (Files::below($this->directory, directoriesToo: true) as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } elseif ($file->getMTime() < $cutoff && @unlink($file->getPathname())) {
                $deleted++;
            }
        }
        return $deleted;
    }

    private function path(string $key): string
    {
        return $this->directory . '/' . substr($key, 0, 2) . '/' . $key . '.html';
    }
}
