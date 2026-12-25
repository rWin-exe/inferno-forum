<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Authenticator;
use Inferno\Auth\Landing;
use Inferno\Auth\Oidc\Identities;
use Inferno\Auth\Oidc\OidcException;
use Inferno\Auth\Oidc\OidcFlowExpired;
use Inferno\Auth\Oidc\OidcResult;
use Inferno\Auth\Oidc\OidcService;
use Inferno\Auth\Oidc\Provider;
use Inferno\Auth\Oidc\Providers;
use Inferno\Auth\PasskeyService;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\EarlyPost\EarlyWriting;
use Inferno\Http\Controller;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Middleware\RequireRecentConfirmation;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Clock;
use Inferno\Legal\LegalService;
use Inferno\Mail\Mailer;
use Inferno\Moderation\RegistrationQueue;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\IpAddress;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Settings;
use Inferno\Support\Logger;
use Inferno\Support\Value;
use Inferno\User\RegistrationMode;
use Inferno\User\SignUp;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserService;
use Inferno\User\UserState;
use Inferno\Validation\Field;
use Time\Duration;

use function Inferno\View\absolute_route;

/**
 * Signing in, and creating an account, with a sign-in provider; and
 * connecting providers to an account under Account → Security.
 *
 * A provider identity is only ever linked deliberately: by a signed-in
 * member who confirmed their password, or by creating a new account with
 * it. An e-mail address the provider reports never joins an existing
 * account, so a provider that lets people claim any address cannot be used
 * to take accounts over. Two-step verification still applies after a
 * provider sign-in.
 *
 * The browser is sent to the provider by following a link, never as the
 * answer to a form: the content security policy lets forms send data to
 * this site only (form-action 'self'), redirects included.
 */
final class OidcController extends Controller
{
    private const string SIGNUP = 'oidc_signup';
    /** How long someone has to pick a user name after coming back from the provider. */
    private const int SIGNUP_SECONDS = 1800;

    public function __construct(
        private readonly OidcService $oidc,
        private readonly Providers $providers,
        private readonly Identities $identities,
        private readonly Authenticator $auth,
        private readonly UserRepository $users,
        private readonly UserService $accounts,
        private readonly PasskeyService $passkeys,
        private readonly Settings $settings,
        private readonly RateLimiter $limiter,
        private readonly LegalService $legal,
        private readonly Mailer $mailer,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Logger $logger,
        private readonly SignUp $signUp,
        private readonly Landing $landing,
        private readonly EarlyWriting $early,
    ) {
    }

    /** Sends the browser to the provider to sign in (the buttons on the sign-in page). */
    #[Get('/auth/oidc/{id:int}', name: 'oidc.start')]
    public function start(Request $request, Visitor $visitor, int $id): Response
    {
        if (!$visitor->isGuest) {
            return $this->redirectTo('home');
        }
        $provider = $this->providers->findEnabled($id) ?? $this->notFound();
        $wait = $this->limiter->hit(RateLimiter::bucket('oidc-start', IpAddress::subnet($request->ip())), 30, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => max(1, $wait->seconds)]));
        }
        try {
            return $this->redirect($this->oidc->begin($provider, $visitor->session, $request->bool('remember')));
        } catch (OidcException $e) {
            $this->logFailure($provider->name, $e);
            $this->flash($this->t('oidc.unavailable', ['provider' => $provider->name]), 'error');
            return $this->redirectTo('login');
        }
    }

    /** Where the provider sends the browser back to. */
    #[Get('/auth/oidc/callback', name: 'oidc.callback')]
    public function callback(Request $request, Visitor $visitor): Response
    {
        $back = $visitor->isGuest ? $this->url('login') : $this->url('account.security', fragment: 'providers');
        $wait = $this->limiter->hit(RateLimiter::bucket('oidc-callback', IpAddress::subnet($request->ip())), 30, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => max(1, $wait->seconds)]));
        }
        try {
            $result = $this->oidc->finish($visitor->session, $request->query);
        } catch (OidcFlowExpired) {
            $this->flash($this->t('oidc.expired'), 'error');
            return $this->redirect($back);
        } catch (OidcException $e) {
            $name = $e->provider !== '' ? $e->provider : $this->t('oidc.the_provider');
            if ($e->getMessage() === 'access_denied') {
                $this->flash($this->t('oidc.cancelled', ['provider' => $name]), 'error');
            } else {
                $this->logFailure($name, $e);
                $this->flash($this->t('oidc.failed', ['provider' => $name]), 'error');
            }
            return $this->redirect($back);
        }

        if ($result->linkUserId > 0) {
            return $this->finishConnecting($visitor, $result);
        }
        $owner = $this->identities->owner($result->provider->id, $result->profile->subject);
        return $owner !== null ? $this->signIn($request, $visitor, $result, $owner) : $this->stranger($visitor, $result);
    }

    #[Get('/auth/oidc/signup', name: 'oidc.signup')]
    public function signupForm(Request $request, Visitor $visitor): Response
    {
        $pending = $this->pendingSignup($visitor);
        $invitation = $this->signUp->invitation($visitor);
        $refusal = $pending === null ? $this->t('oidc.expired') : $this->signUp->refusal($visitor, $invitation);
        if ($pending === null || $refusal !== null) {
            return $this->giveUpSignup($visitor, (string) $refusal);
        }
        return $this->render('auth/oidc-signup', [
            'provider' => $pending['provider'],
            'invitation' => $invitation,
            'openWithout' => $this->signUp->isOpenTo(null),
            'sparesApproval' => $this->signUp->sparesApproval($invitation),
            'email' => $pending['email'],
            'emailVerified' => $pending['verified'],
            'suggestedName' => $pending['name'],
            'legal' => $this->legal->current(),
            'noteMax' => $this->signUp->noteLength($invitation),
            ...$this->early->card($visitor, $this->signUp->firstState($invitation, $pending['verified']), $this->signUp->needsApproval($invitation)),
        ]);
    }

    #[Post('/auth/oidc/signup', name: 'oidc.signup.submit')]
    public function signup(Request $request, Visitor $visitor): Response
    {
        $pending = $this->pendingSignup($visitor);
        $invitation = $this->signUp->invitation($visitor);
        $refusal = $pending === null ? $this->t('oidc.expired') : $this->signUp->refusal($visitor, $invitation);
        if ($pending === null || $refusal !== null) {
            return $this->giveUpSignup($visitor, (string) $refusal);
        }
        $this->signUp->throttle($visitor, $invitation);
        $input = $this->validate($request, [
            'username' => Field::text()->required()->max(50),
            ...($pending['verified'] ? [] : ['email' => Field::email()->required()]),
            'note' => Field::textarea()->max(RegistrationQueue::NOTE_MAX),
        ]);
        // The provider's address when it vouches for it; else the one the member typed.
        $email = $pending['verified'] ? $pending['email'] : $input->string('email');
        $this->signUp->assertAcceptable($request, $email);
        $provider = $pending['provider'];
        $user = $this->signUp->create(
            $visitor,
            $input->string('username'),
            $email,
            null,
            $input->string('note'),
            $invitation,
            // The provider vouches that the address is the person's: as good as a confirmation link.
            emailProven: $pending['verified'],
            source: 'provider',
            timezone: $request->string('timezone'),
            alongside: function (User $user) use ($provider, $pending): void {
                if (!$this->identities->link($provider->id, $pending['subject'], $user->id, $pending['email'])) {
                    // Someone finished the same sign-up a moment ago (a second tab, a double click).
                    throw new ValidationException(['username' => $this->t('oidc.expired')]);
                }
            },
        );
        $visitor->session->remove(self::SIGNUP);
        $this->auth->logProviderSignIn($user, $provider->name, $request, true);
        return $this->redirect($this->landing->signIn(
            $visitor->session,
            $user,
            $request,
            $this->signUp->welcome($user),
            $pending['remember'],
            onward: $user->state === UserState::Valid,
        ));
    }

    /**
     * Connects a provider to the member's account. The password is asked
     * first, so a taken-over session alone cannot add a way in. The answer
     * is a page with a link to the provider (see the class comment).
     */
    #[Post('/account/security/providers/{id:int}/connect', name: 'account.providers.connect', middleware: [RequireMember::class, RequireRecentConfirmation::class])]
    public function connect(Request $request, Visitor $visitor, int $id): Response
    {
        $user = $visitor->requireMember();
        $provider = $this->providers->findEnabled($id) ?? $this->notFound();
        if ($user->state !== UserState::Valid) {
            throw new ValidationException(['connect_' . $provider->id => $this->t('oidc.confirm_first')]);
        }
        try {
            $url = $this->oidc->begin($provider, $visitor->session, false, $user->id);
        } catch (OidcException $e) {
            $this->logFailure($provider->name, $e);
            $this->flash($this->t('oidc.unavailable', ['provider' => $provider->name]), 'error');
            return $this->redirectTo('account.security', fragment: 'providers');
        }
        return $this->render('auth/oidc-continue', ['provider' => $provider, 'url' => $url]);
    }

    /** Disconnects a provider, unless it is the member's last way to sign in. */
    #[Post('/account/security/providers/{id:int}/disconnect', name: 'account.providers.disconnect', middleware: [RequireMember::class, RequireRecentConfirmation::class])]
    public function disconnect(Visitor $visitor, int $id): Response
    {
        $user = $visitor->requireMember();
        $removed = $this->db->transaction(function () use ($user, $id): bool {
            if (!$this->identities->unlink($user->id, $id)) {
                return false;
            }
            if (!$user->hasPassword() && $this->passkeys->forUser($user->id) === [] && $this->identities->usableCountFor($user->id) === 0) {
                throw new ValidationException(['providers' => $this->t('oidc.last_way')]);
            }
            return true;
        });
        if ($removed) {
            $this->flash($this->t('oidc.disconnected', ['provider' => $this->providers->find($id)->name ?? '']));
        }
        return $this->redirectTo('account.security', fragment: 'providers');
    }

    private function finishConnecting(Visitor $visitor, OidcResult $result): Response
    {
        $name = $result->provider->name;
        $user = $visitor->user;
        if ($user === null || $user->id !== $result->linkUserId || $user->state !== UserState::Valid) {
            $this->flash($this->t('oidc.failed', ['provider' => $name]), 'error');
            return $this->redirectTo($user === null ? 'login' : 'account.security');
        }
        $providerId = $result->provider->id;
        $owner = $this->identities->owner($providerId, $result->profile->subject);
        if ($owner === null && !$this->identities->has($user->id, $providerId)
            && $this->identities->link($providerId, $result->profile->subject, $user->id, $result->profile->email)) {
            $this->tellMember($user, $result->provider);
            $this->flash($this->t('oidc.connected', ['provider' => $name]));
            return $this->redirectTo('account.security', fragment: 'providers');
        }
        // Not linked: asked again, as another tab may have linked it a moment ago.
        $owner = $this->identities->owner($providerId, $result->profile->subject);
        match (true) {
            $owner === $user->id => $this->flash($this->t('oidc.already_connected', ['provider' => $name])),
            $owner !== null => $this->flash($this->t('oidc.taken', ['provider' => $name]), 'error'),
            default => $this->flash($this->t('oidc.other_account', ['provider' => $name]), 'error'),
        };
        return $this->redirectTo('account.security', fragment: 'providers');
    }

    private function signIn(Request $request, Visitor $visitor, OidcResult $result, int $userId): Response
    {
        $name = $result->provider->name;
        $user = $this->users->find($userId);
        if ($user === null) {
            $this->flash($this->t('oidc.failed', ['provider' => $name]), 'error');
            return $this->redirectTo('login');
        }
        if ($user->state === UserState::Disabled) {
            $this->auth->logProviderSignIn($user, $name, $request, false, 'provider_disabled');
            $this->flash($this->t('auth.account_disabled'), 'error');
            return $this->redirectTo('login');
        }
        $this->identities->touch($result->provider->id, $result->profile->subject, $result->profile->email);
        if ($user->hasTwoFactor) {
            $this->auth->logProviderSignIn($user, $name, $request, true, 'provider_2fa_pending');
            $this->auth->awaitSecondFactor($visitor->session, $user, $result->remember);
            return $this->redirectTo('login.two-factor');
        }
        $this->auth->logProviderSignIn($user, $name, $request, true);
        return $this->redirect($this->landing->signIn(
            $visitor->session,
            $user,
            $request,
            $this->t('auth.logged_in', ['name' => $user->username]),
            $result->remember,
        ));
    }

    /** Someone the board does not know yet: an account may be made for them. */
    private function stranger(Visitor $visitor, OidcResult $result): Response
    {
        $name = $result->provider->name;
        if (!$visitor->isGuest) {
            $this->flash($this->t('oidc.not_connected', ['provider' => $name]), 'error');
            return $this->redirectTo('account.security', fragment: 'providers');
        }
        if (!$result->provider->allowRegistration || !$this->signUp->isOpenTo($this->signUp->invitation($visitor))) {
            $byInvitation = $result->provider->allowRegistration && RegistrationMode::of($this->settings) === RegistrationMode::Invite;
            $this->flash($this->t($byInvitation ? 'oidc.no_account_invite' : 'oidc.no_account', ['provider' => $name]), 'error');
            return $this->redirectTo('login');
        }
        // Never join an existing account by its address: its owner connects the provider themselves.
        if ($result->profile->email !== '' && $this->users->emailTaken($result->profile->email)) {
            $this->flash($this->t('oidc.email_taken', ['provider' => $name]), 'error');
            return $this->redirectTo('login');
        }
        $visitor->session->set(self::SIGNUP, [
            'provider' => $result->provider->id,
            'subject' => $result->profile->subject,
            'email' => $result->profile->email,
            'verified' => $result->profile->emailVerified,
            'name' => $this->accounts->suggestUsername($result->profile->names),
            'remember' => $result->remember,
            'started' => $this->clock->timestamp(),
        ]);
        return $this->redirectTo('oidc.signup');
    }

    /**
     * @return array{provider: Provider, subject: string, email: string, verified: bool, name: string, remember: bool}|null
     */
    private function pendingSignup(Visitor $visitor): ?array
    {
        $pending = $visitor->session->get(self::SIGNUP);
        if (!$visitor->isGuest || !is_array($pending) || !is_int($pending['started'] ?? null)
            || $this->clock->timestamp() - $pending['started'] > self::SIGNUP_SECONDS || !is_string($pending['subject'] ?? null)) {
            return null;
        }
        $provider = $this->providers->findEnabled(Value::int($pending['provider'] ?? null));
        if ($provider === null || !$provider->allowRegistration) {
            return null;
        }
        return [
            'provider' => $provider,
            'subject' => $pending['subject'],
            'email' => Value::string($pending['email'] ?? null),
            'verified' => (bool) ($pending['verified'] ?? false) && Value::string($pending['email'] ?? null) !== '',
            'name' => Value::string($pending['name'] ?? null),
            'remember' => (bool) ($pending['remember'] ?? false),
        ];
    }

    /** The sign-up cannot be finished: back to the sign-in page, which says why. */
    private function giveUpSignup(Visitor $visitor, string $reason): Response
    {
        $visitor->session->remove(self::SIGNUP);
        $this->flash($reason, 'error');
        return $this->redirectTo('login');
    }

    /** A new way into the account: the member hears of it, in case it was not them. */
    private function tellMember(User $user, Provider $provider): void
    {
        if (!$user->hasConfirmedEmail) {
            return;
        }
        $this->mailer->send($user->email, $this->t('emails.provider_connected_subject', ['provider' => $provider->name]), 'provider_connected', [
            'name' => $user->username,
            'provider' => $provider->name,
            'url' => absolute_route('account.security', fragment: 'providers'),
        ], $user->username);
    }

    private function logFailure(string $provider, OidcException $e): void
    {
        $this->logger->warning('Signing in with a provider did not work.', ['provider' => $provider, 'reason' => $e->getMessage()]);
    }
}
