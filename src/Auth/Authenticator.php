<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Http\Cookie;
use Inferno\Http\Request;
use Inferno\Kernel\Clock;
use Inferno\Push\PushSubscriptions;
use Inferno\Security\CsrfGuard;
use Inferno\Security\Keyring;
use Inferno\Security\IpAddress;
use Inferno\Security\RateLimiter;
use Inferno\Session\Session;
use Inferno\Session\SessionStore;
use Inferno\Support\Token;
use Inferno\Support\Value;
use Inferno\User\PasswordHasher;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\User\UsernamePolicy;
use SensitiveParameter;
use Time\Duration;

/**
 * Sign-in, sign-out and "stay logged in" handling.
 *
 * - Unknown accounts cost the same Argon2id verification as known ones, so
 *   response timing does not reveal which usernames exist.
 * - Attempts are throttled per network (an IPv4 address or IPv6 /64), per
 *   account from one network, and per account from browsers it was not
 *   signed in with before. Each attempt takes its slot before the password
 *   is checked, so parallel guesses cannot slip past the limits, and a
 *   success gives its slots back. Nobody can lock the owner out of their
 *   account from elsewhere: their own browsers only count against the
 *   per-network limits.
 * - Sessions are pinned to a fingerprint of the password hash: changing the
 *   password (anywhere) ends every other session.
 */
final class Authenticator
{
    /** Per account from one network, in 15 minutes. */
    private const int MAX_ATTEMPTS_PER_ACCOUNT = 6;
    /** Per account from browsers it was not used with, from anywhere, in 15 minutes. */
    private const int MAX_ATTEMPTS_PER_ACCOUNT_ANYWHERE = 50;
    private const int MAX_ATTEMPTS_PER_IP = 30;

    /** @var list<Cookie> */
    private array $cookies = [];

    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordHasher $hasher,
        private readonly RateLimiter $limiter,
        private readonly RememberTokens $remember,
        private readonly CsrfGuard $csrf,
        private readonly SessionStore $sessions,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Keyring $keyring,
        private readonly Cache $cache,
        private readonly UsernamePolicy $usernames,
        private readonly SignInAlerts $signIns,
        private readonly PushSubscriptions $push,
        private readonly RecentConfirmation $confirmation,
    ) {
    }

    public function attempt(string $login, #[SensitiveParameter] string $password, Request $request): LoginResult
    {
        $ip = $request->ip();
        $window = Duration::fromMinutes(15);
        // Resolve first: every spelling of an account (case, width, invisible characters,
        // username or e-mail) must share one throttle bucket. Unknown logins are keyed on
        // their canonical form. The lookup happens either way, so timing is unaffected.
        $user = $this->users->findByLogin($login);
        $account = $user !== null ? 'id:' . $user->id : $this->canonicalLogin($login);
        // An IPv6 connection usually gets a whole /64, so it counts as one address here.
        $network = IpAddress::subnet($ip);
        $limits = [
            RateLimiter::bucket('login:ip', $network) => self::MAX_ATTEMPTS_PER_IP,
            RateLimiter::bucket('login:account-network', $account . '@' . $network) => self::MAX_ATTEMPTS_PER_ACCOUNT,
        ];
        if ($user === null || !$this->signIns->knows($user->id, $request)) {
            $limits[RateLimiter::bucket('login:account', $account)] = self::MAX_ATTEMPTS_PER_ACCOUNT_ANYWHERE;
        }
        $taken = [];
        foreach ($limits as $bucket => $limit) {
            $wait = $this->limiter->consume($bucket, $limit, $window);
            if ($wait !== null) {
                // Not logged: someone hammering the form would otherwise write a row per request.
                $this->refund($taken);
                return new LoginResult(LoginStatus::Throttled, retryAfter: $wait);
            }
            $taken[] = $bucket;
        }

        // Always run one Argon2id verification so timing does not leak whether an account
        // exists, or whether it has a password at all (accounts made through a provider do not).
        $hasPassword = $user !== null && $user->hasPassword();
        $valid = $this->hasher->verify($password, $hasPassword ? $user->passwordHash : $this->dummyHash()) && $hasPassword;

        if (!$valid) {
            // The slots taken above stay taken.
            $this->log($user->id ?? 0, $login, $request, false, match (true) {
                $user === null => 'unknown_account',
                !$hasPassword => 'no_password',
                default => 'bad_password',
            });
            return new LoginResult(LoginStatus::InvalidCredentials);
        }

        if ($user->state === UserState::Disabled) {
            $this->log($user->id, $login, $request, false, 'disabled');
            return new LoginResult(LoginStatus::Disabled);
        }

        // A success does not count, and ends the count from this network.
        $this->refund($taken);
        $this->limiter->clear(RateLimiter::bucket('login:account-network', $account . '@' . $network));
        if ($this->hasher->needsRehash($user->passwordHash)) {
            $this->users->update($user->id, ['password_hash' => $this->hasher->hash($password)]);
            $user = $this->users->find($user->id) ?? $user;
        }

        if ($user->hasTwoFactor) {
            $this->log($user->id, $login, $request, true, 'password_ok_2fa_pending');
            return new LoginResult(LoginStatus::TwoFactorRequired, $user);
        }

        $this->log($user->id, $login, $request, true, '');
        return new LoginResult(LoginStatus::Success, $user);
    }

    /**
     * @param list<string> $buckets
     */
    private function refund(array $buckets): void
    {
        foreach ($buckets as $bucket) {
            $this->limiter->refund($bucket);
        }
    }

    private function canonicalLogin(string $login): string
    {
        $login = trim($login);
        return str_contains($login, '@') ? mb_strtolower($login) : $this->usernames->key($login);
    }

    /**
     * Establishes an authenticated session for $user and remembers the
     * browser, reporting it to the member if the account was not used with it
     * before.
     *
     * @param bool $report false where the member just proved they own their e-mail address (a password reset)
     */
    public function login(Session $session, User $user, bool $remember, Request $request, bool $report = true): void
    {
        $session->regenerate();
        foreach (['two_factor_user', 'two_factor_remember', 'two_factor_started'] as $key) {
            $session->remove($key);
        }
        $session->set('user_id', $user->id);
        $session->set('auth_fp', $this->fingerprint($user));
        // Signing in proves who it is: the Admin control panel and account changes need no second proof right away.
        $this->confirmation->confirmed($session, $user->id);
        $this->csrf->rotate();

        if ($remember) {
            $token = $this->remember->issue($user->id, $request->userAgent());
            $this->cookies[] = $this->rememberCookie($token['value'], $token['expires'], $request);
        }
        $this->users->update($user->id, ['last_activity_at' => $this->clock->timestamp()]);
        $this->cookies[] = $this->signIns->signedIn($user, $request, $report);
    }

    public function logout(Session $session, Request $request): void
    {
        $userId = Value::int($session->get('user_id'));
        if ($userId > 0) {
            // Whoever uses the browser next does not get the member's notifications.
            $this->push->removeBrowser($userId, $this->signIns->browserHash($userId, $request));
        }
        $name = Cookie::nameFor($request, RememberTokens::COOKIE);
        $cookie = $request->cookie($name);
        if ($cookie !== null) {
            $this->remember->revoke($cookie);
            $this->cookies[] = Cookie::forget($name, $request->isSecure());
        }
        $session->invalidate();
        $this->csrf->rotate();
    }

    /**
     * Ends all other sessions and remember tokens (after a password change
     * or on request), keeping the current session signed in. The browsers
     * used so far become strangers again, except the current one, and their
     * push subscriptions end.
     */
    public function logoutOtherDevices(User $user, Session $current, ?Request $request = null): void
    {
        $this->sessions->destroyForUser($user->id, $current->token);
        $this->remember->revokeAll($user->id);
        $this->signIns->forgetOthers($user->id, $request);
        $this->push->removeOtherBrowsers($user->id, $request !== null ? $this->signIns->browserHash($user->id, $request) : '');
        $refreshed = $this->users->find($user->id);
        if ($refreshed !== null) {
            $current->set('auth_fp', $this->fingerprint($refreshed));
        }
    }

    /**
     * Signs a member out everywhere, for someone else's action on the account:
     * an administrator who reset its password or two-step verification, or
     * closed it. Every session, remember token, known browser and push
     * subscription ends.
     */
    public function logoutEverywhere(int $userId): void
    {
        $this->sessions->destroyForUser($userId);
        $this->remember->revokeAll($userId);
        $this->signIns->forgetOthers($userId, null);
        $this->push->removeOtherBrowsers($userId, '');
    }

    /**
     * Restores a member from a remember-me cookie, rotating the token.
     */
    public function resumeFromCookie(Session $session, Request $request): ?User
    {
        $name = Cookie::nameFor($request, RememberTokens::COOKIE);
        $cookie = $request->cookie($name);
        if ($cookie === null) {
            return null;
        }

        $result = $this->remember->consume($cookie, $request->userAgent());
        $user = $result !== null ? $this->users->findWithPermissions($result['user_id']) : null;
        if ($result === null || $user === null || $user->state === UserState::Disabled) {
            $this->cookies[] = Cookie::forget($name, $request->isSecure());
            return null;
        }

        $session->regenerate();
        $session->set('user_id', $user->id);
        $session->set('auth_fp', $this->fingerprint($user));
        $this->csrf->rotate();
        if ($result['value'] !== null) {
            $this->cookies[] = $this->rememberCookie($result['value'], $result['expires'], $request);
        }
        return $user;
    }

    /** Binds a session to the current password; any password change invalidates it. */
    public function fingerprint(User $user): string
    {
        return substr(bin2hex($this->keyring->mac('remember', 'session:' . $user->id . ':' . $user->passwordHash)), 0, 24);
    }

    public function sessionIsValidFor(Session $session, User $user): bool
    {
        return hash_equals($this->fingerprint($user), Value::string($session->get('auth_fp')));
    }

    /**
     * @return list<Cookie>
     */
    public function pendingCookies(): array
    {
        return $this->cookies;
    }

    private function rememberCookie(string $value, int $expires, Request $request): Cookie
    {
        return new Cookie(Cookie::nameFor($request, RememberTokens::COOKIE), $value, $expires, secure: $request->isSecure());
    }

    private function dummyHash(): string
    {
        return $this->cache->remember('auth.dummy_hash', null, fn (): string => $this->hasher->hash(Token::generate()));
    }

    /**
     * Holds a sign-in back until the member enters a code from their
     * authenticator app (see AuthController::twoFactor()).
     */
    public function awaitSecondFactor(Session $session, User $user, bool $remember): void
    {
        $session->regenerate();
        $session->set('two_factor_user', $user->id);
        $session->set('two_factor_remember', $remember);
        $session->set('two_factor_started', $this->clock->timestamp());
    }

    /**
     * Records a sign-in through a provider in the member's sign-in history.
     *
     * @param string $reason 'provider', 'provider_2fa_pending' or 'provider_disabled'
     */
    public function logProviderSignIn(User $user, string $provider, Request $request, bool $success, string $reason = 'provider'): void
    {
        $this->log($user->id, $provider, $request, $success, $reason);
    }

    /** Records a sign-in attempt with a passkey in the member's sign-in history. */
    public function logPasskeyAttempt(?User $user, Request $request, bool $success, string $reason = ''): void
    {
        $this->log($user->id ?? 0, $user->username ?? '', $request, $success, $success ? 'passkey' : 'passkey_' . $reason);
    }

    private function log(int $userId, string $login, Request $request, bool $success, string $reason): void
    {
        $this->db->insert('login_log', [
            'user_id' => $userId,
            // What was typed for an account that does not exist is not kept: it may be a password.
            'login' => $userId > 0 ? mb_substr($login, 0, 100) : '',
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'success' => $success,
            'reason' => $reason,
            'created_at' => $this->clock->timestamp(),
        ]);
    }
}
