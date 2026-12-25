<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Database\Connection;
use Inferno\Http\Cookie;
use Inferno\Http\Request;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Kernel\Clock;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\Routing\Router;
use Inferno\Security\Keyring;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Token;
use Inferno\User\User;
use Inferno\View\Runtime;
use Time\Duration;

/**
 * Sign-in alerts. Each browser a member signs in with gets a random token in
 * a long-lived cookie, and the account keeps a keyed hash of it: per account,
 * so the same browser cannot be followed across accounts from the database.
 * A sign-in from a browser the account was not used with before is reported
 * to the member by e-mail, with what they need to recognise it and what to do
 * if it was not them.
 */
final readonly class SignInAlerts
{
    public const string COOKIE = 'inferno_browser';
    /** Browsers not used for this long are forgotten, and their cookie expires. */
    public const int KEEP_DAYS = 400;
    /** Per account; the ones used longest ago go first. */
    private const int MAX_BROWSERS = 50;
    private const int MAX_ALERTS_PER_HOUR = 5;
    private const string TOKEN = '/^[A-Za-z0-9_-]{43}$/';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Keyring $keyring,
        private RateLimiter $limiter,
        private JobQueue $queue,
        private Settings $settings,
        private LocaleNegotiator $locales,
        private Router $router,
    ) {
    }

    /**
     * Records the browser a member just signed in with, and reports it if the
     * account was not used with it before. The first browser an account
     * records is never reported: that is a new account, or the first sign-in
     * since alerts exist.
     *
     * @param bool $report false where the member just proved they own the address the alert would go to
     * @return Cookie the browser's cookie, to set or refresh
     */
    public function signedIn(User $user, Request $request, bool $report = true): Cookie
    {
        $token = $this->presented($request) ?? Token::generate();
        [$known, $first] = $this->record($user->id, $token, $request->userAgent());
        if (!$known && !$first && $report) {
            $this->report($user, $request);
        }
        return $this->cookie($token, $request);
    }

    /**
     * A member who is signed in, but whose browser has lost its token (its
     * cookie was deleted on its own): it gets a new one without a report, so
     * that a stranger's sign-in later stands out.
     */
    public function seen(User $user, Request $request): ?Cookie
    {
        if ($this->presented($request) !== null) {
            return null;
        }
        $token = Token::generate();
        $this->record($user->id, $token, $request->userAgent());
        return $this->cookie($token, $request);
    }

    /**
     * After a password change or reset, or "sign out everywhere else", the
     * browsers used so far are strangers again: a sign-in from any of them is
     * reported. The browser doing it stays known.
     */
    public function forgetOthers(int $userId, ?Request $request): void
    {
        $token = $request !== null ? $this->presented($request) : null;
        $this->db->execute(
            'DELETE FROM known_browsers WHERE user_id = ? AND token_hash <> ?',
            [$userId, $token !== null ? $this->hash($userId, $token) : ''],
        );
    }

    /**
     * The keyed hash that stands for this browser in the member's account,
     * or '' where it has no cookie yet. Push subscriptions carry it, so that
     * signing out here, or everywhere else, ends them too.
     */
    public function browserHash(int $userId, Request $request): string
    {
        $token = $this->presented($request);
        return $token !== null ? $this->hash($userId, $token) : '';
    }

    /** Whether the member signed in with this browser before (and it was not forgotten since). */
    public function knows(int $userId, Request $request): bool
    {
        $hash = $this->browserHash($userId, $request);
        return $hash !== '' && $this->db->scalar('SELECT 1 FROM known_browsers WHERE user_id = ? AND token_hash = ?', [$userId, $hash]) !== null;
    }

    /** Browsers not used for KEEP_DAYS are forgotten, like their cookie (background task). */
    public function forgetUnused(): int
    {
        return $this->db->execute(
            'DELETE FROM known_browsers WHERE last_used_at < ?',
            [$this->clock->timestamp() - self::KEEP_DAYS * 86_400],
        );
    }

    /**
     * @return list<array{user_agent: string, created_at: int, last_used_at: int, current: bool}>
     */
    public function forUser(int $userId, ?Request $request = null): array
    {
        $token = $request !== null ? $this->presented($request) : null;
        $current = $token !== null ? $this->hash($userId, $token) : '';
        return array_map(static fn (array $row): array => [
            'user_agent' => (string) $row['user_agent'],
            'created_at' => (int) $row['created_at'],
            'last_used_at' => (int) $row['last_used_at'],
            'current' => $current !== '' && hash_equals((string) $row['token_hash'], $current),
        ], $this->db->select('SELECT token_hash, user_agent, created_at, last_used_at FROM known_browsers WHERE user_id = ? ORDER BY last_used_at DESC', [$userId]));
    }

    private function presented(Request $request): ?string
    {
        $value = $request->cookie(Cookie::nameFor($request, self::COOKIE));
        return is_string($value) && preg_match(self::TOKEN, $value) === 1 ? $value : null;
    }

    private function cookie(string $token, Request $request): Cookie
    {
        return new Cookie(Cookie::nameFor($request, self::COOKIE), $token, $this->clock->timestamp() + self::KEEP_DAYS * 86_400, secure: $request->isSecure());
    }

    private function hash(int $userId, string $token): string
    {
        return bin2hex($this->keyring->mac('browser', $userId . ':' . $token));
    }

    /**
     * @return array{0: bool, 1: bool} whether the account knew the browser, and whether it is the account's first
     */
    private function record(int $userId, string $token, string $agent): array
    {
        $hash = $this->hash($userId, $token);
        $now = $this->clock->timestamp();
        $agent = mb_substr($agent, 0, 255);
        return $this->db->transaction(function (Connection $db) use ($userId, $hash, $now, $agent): array {
            // Marked once, so an account whose browsers were all forgotten is still reported on.
            $first = $db->execute('UPDATE users SET browsers_recorded_at = ? WHERE id = ? AND browsers_recorded_at = 0', [$now, $userId]) > 0;
            // Looked up rather than judged by the update: MySQL counts only rows an update changed.
            if ($db->scalar('SELECT 1 FROM known_browsers WHERE user_id = ? AND token_hash = ?', [$userId, $hash]) !== null) {
                $db->execute('UPDATE known_browsers SET last_used_at = ?, user_agent = ? WHERE user_id = ? AND token_hash = ?', [$now, $agent, $userId, $hash]);
                return [true, $first];
            }
            $db->upsert('known_browsers', ['user_id' => $userId, 'token_hash' => $hash, 'user_agent' => $agent, 'created_at' => $now, 'last_used_at' => $now], ['user_id', 'token_hash']);
            $stale = array_slice(array_map(
                static fn (array $row): string => (string) $row['token_hash'],
                $db->select('SELECT token_hash FROM known_browsers WHERE user_id = ? ORDER BY last_used_at DESC, created_at DESC', [$userId]),
            ), self::MAX_BROWSERS);
            if ($stale !== []) {
                $db->execute('DELETE FROM known_browsers WHERE user_id = ? AND token_hash IN (?)', [$userId, $stale]);
            }
            return [false, $first];
        });
    }

    private function report(User $user, Request $request): void
    {
        // An address nobody confirmed may not be the member's: it learns nothing about their sign-ins.
        if (!$user->signInAlerts || !$user->hasConfirmedEmail) {
            return;
        }
        if ($this->limiter->hit(RateLimiter::bucket('sign-in-alert', (string) $user->id), self::MAX_ALERTS_PER_HOUR, Duration::fromHours(1)) !== null) {
            return;
        }
        $board = $this->settings->string(Setting::BoardTitle);
        SendMail::queue(
            $this->queue,
            $user->email,
            $user->username,
            $this->locales->forMember($user->locale),
            'emails.sign_in_subject',
            ['board' => $board],
            'sign_in',
            [
                'name' => $user->username,
                'board_name' => $board,
                'user_agent' => mb_substr($request->userAgent(), 0, 255),
                'ip' => $request->ip(),
                'at' => $this->clock->timestamp(),
                'security_url' => Runtime::address()->origin . $this->router->url('account.security'),
                'reset_url' => Runtime::address()->origin . $this->router->url('password.forgot'),
            ],
            timezone: $user->timezone,
        );
    }
}
