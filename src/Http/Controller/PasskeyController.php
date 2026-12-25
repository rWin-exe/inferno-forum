<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Authenticator;
use Inferno\Auth\Landing;
use Inferno\Auth\PasskeyService;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Middleware\RequireRecentConfirmation;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\IpAddress;
use Inferno\Security\RateLimiter;
use Inferno\Security\WebAuthn\WebAuthnException;
use Inferno\Support\Logger;
use Inferno\User\UserState;
use Time\Duration;

/**
 * Passkeys: adding and managing them in the account, and signing in with
 * one. The ceremonies need JavaScript (the browser's WebAuthn API); without
 * it, members sign in with their password as before.
 */
final class PasskeyController extends Controller
{
    public function __construct(
        private readonly PasskeyService $passkeys,
        private readonly Authenticator $auth,
        private readonly RateLimiter $limiter,
        private readonly Logger $logger,
        private readonly Landing $landing,
    ) {
    }

    #[Post('/account/passkeys/options', name: 'account.passkeys.options', middleware: [RequireMember::class, RequireRecentConfirmation::class])]
    public function registrationOptions(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        // Until the account is active, it may belong to someone who registered with an address that is not theirs.
        if ($user->state !== UserState::Valid) {
            throw new ForbiddenException($this->t('account.setup_after_activation'));
        }
        $wait = $this->limiter->hit(RateLimiter::bucket('passkey-add', (string) $user->id), 10, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        // A stolen session is not enough to plant a lasting way in: the route needs a recent confirmation.
        return $this->json(['publicKey' => $this->passkeys->registrationOptions($visitor->session, $user)]);
    }

    #[Post('/account/passkeys', name: 'account.passkeys.add', middleware: [RequireMember::class, RequireRecentConfirmation::class])]
    public function add(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        if ($user->state !== UserState::Valid) {
            throw new ForbiddenException($this->t('account.setup_after_activation'));
        }
        $credential = $request->input('credential');
        try {
            $passkey = $this->passkeys->register($visitor->session, $user, is_array($credential) ? $credential : [], $request->string('name'));
        } catch (WebAuthnException $e) {
            $this->logger->info('Passkey registration refused: ' . $e->getMessage(), ['user_id' => $user->id]);
            return $this->json(['error' => $this->t('passkeys.add_failed')], 422);
        }
        $this->flash($this->t('passkeys.added', ['name' => $passkey->name]));
        return $this->json(['ok' => true, 'redirect' => $this->url('account.security')]);
    }

    #[Post('/account/passkeys/{id:int}/rename', name: 'account.passkeys.rename', middleware: [RequireMember::class, RequireRecentConfirmation::class])]
    public function rename(Request $request, Visitor $visitor, int $id): Response
    {
        $this->passkeys->rename($visitor->requireMember(), $id, $request->string('name'));
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('account.security');
    }

    #[Post('/account/passkeys/{id:int}/delete', name: 'account.passkeys.delete', middleware: [RequireMember::class, RequireRecentConfirmation::class])]
    public function delete(Visitor $visitor, int $id): Response
    {
        if ($this->passkeys->delete($visitor->requireMember(), $id)) {
            $this->flash($this->t('passkeys.removed'));
        }
        return $this->redirectTo('account.security');
    }

    #[Post('/login/passkey/options', name: 'login.passkey.options')]
    public function loginOptions(Visitor $visitor): Response
    {
        return $this->json(['publicKey' => $this->passkeys->loginOptions($visitor->session)]);
    }

    #[Post('/login/passkey', name: 'login.passkey')]
    public function login(Request $request, Visitor $visitor): Response
    {
        if (!$visitor->isGuest) {
            return $this->json(['redirect' => $this->url('home')]);
        }
        $bucket = RateLimiter::bucket('login:passkey', IpAddress::subnet($request->ip()));
        // Counted before the check, so parallel attempts cannot pass it together.
        $wait = $this->limiter->consume($bucket, 20, Duration::fromMinutes(15));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => $wait->seconds]));
        }
        $credential = $request->input('credential');
        try {
            $user = $this->passkeys->authenticate($visitor->session, is_array($credential) ? $credential : []);
        } catch (WebAuthnException $e) {
            $this->auth->logPasskeyAttempt(null, $request, false, 'refused');
            $this->logger->info('Passkey sign-in refused: ' . $e->getMessage());
            return $this->json(['error' => $this->t('passkeys.login_failed')], 422);
        }
        if ($user->state === UserState::Disabled) {
            $this->auth->logPasskeyAttempt($user, $request, false, 'disabled');
            return $this->json(['error' => $this->t('auth.account_disabled')], 422);
        }

        $this->limiter->refund($bucket);
        // A passkey with user verification is itself a second factor: no code is asked for.
        $target = $this->landing->signIn($visitor->session, $user, $request, $this->t('auth.logged_in', ['name' => $user->username]), $request->bool('remember'));
        $this->auth->logPasskeyAttempt($user, $request, true);
        return $this->json(['redirect' => $target]);
    }
}
