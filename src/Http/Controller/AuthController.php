<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\AccountRecovery;
use Inferno\Auth\Authenticator;
use Inferno\Auth\EmailConfirmation;
use Inferno\Auth\Landing;
use Inferno\Auth\LoginStatus;
use Inferno\Auth\Oidc\Provider;
use Inferno\Auth\Oidc\Providers;
use Inferno\Auth\PasskeyService;
use Inferno\Auth\TwoFactorService;
use Inferno\Auth\UserTokens;
use Inferno\Auth\Visitor;
use Inferno\EarlyPost\EarlyOutcome;
use Inferno\EarlyPost\EarlyPublisher;
use Inferno\EarlyPost\EarlyWriting;
use Inferno\Forum\LanguageSections;
use Inferno\Http\Controller;
use Inferno\Http\Exception\BadRequestException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\LocalUrl;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Language;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Kernel\Clock;
use Inferno\Legal\LegalService;
use Inferno\Moderation\RegistrationQueue;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\IpAddress;
use Inferno\Security\RateLimiter;
use Inferno\Security\RegistrationCheck;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Value;
use Inferno\User\PasswordPolicy;
use Inferno\User\SignUp;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserService;
use Inferno\User\UserState;
use Inferno\Validation\Field;
use Inferno\View\Runtime;
use Time\Duration;

final class AuthController extends Controller
{
    private const int TWO_FACTOR_WINDOW = 300;

    public function __construct(
        private readonly Authenticator $auth,
        private readonly UserRepository $users,
        private readonly UserService $userService,
        private readonly UserTokens $tokens,
        private readonly TwoFactorService $twoFactor,
        private readonly RateLimiter $limiter,
        private readonly Settings $settings,
        private readonly PasswordPolicy $passwords,
        private readonly Clock $clock,
        private readonly LocaleNegotiator $locales,
        private readonly LegalService $legal,
        private readonly RegistrationCheck $check,
        private readonly PasskeyService $passkeys,
        private readonly EmailConfirmation $confirmation,
        private readonly Providers $providers,
        private readonly SignUp $signUp,
        private readonly AccountRecovery $recovery,
        private readonly JobQueue $queue,
        private readonly Landing $landing,
        private readonly EarlyWriting $early,
        private readonly EarlyPublisher $publisher,
        private readonly LanguageSections $languages,
    ) {
    }

    #[Get('/login', name: 'login')]
    public function loginForm(Request $request, Visitor $visitor): Response
    {
        if (!$visitor->isGuest) {
            return $this->redirectTo('home');
        }
        $this->rememberReturn($request, $visitor);
        return $this->render('auth/login', [
            'passkeys' => $this->passkeys->relyingParty()->supported(),
            'providers' => $this->providers->enabled(),
            ...$this->early->card($visitor),
        ]);
    }

    #[Post('/login', name: 'login.submit')]
    public function login(Request $request, Visitor $visitor): Response
    {
        $input = $this->validate($request, [
            'login' => Field::text()->required()->max(254),
            'password' => Field::secret()->required()->max(4096),
            'remember' => Field::bool(),
        ]);

        $result = $this->auth->attempt($input->string('login'), $input->string('password'), $request);
        $fail = fn (string $message): ValidationException => new ValidationException(['password' => $message], ['login' => $input->string('login')]);

        return match ($result->status) {
            LoginStatus::Throttled => throw $fail($this->t('auth.throttled', ['seconds' => $result->retryAfter->seconds ?? 60])),
            LoginStatus::InvalidCredentials => throw $fail($this->t('auth.invalid_credentials')),
            LoginStatus::Disabled => throw $fail($this->t('auth.account_disabled')),
            LoginStatus::TwoFactorRequired => $this->beginTwoFactor($visitor, $result->user, $input->bool('remember')),
            LoginStatus::Success => $this->completeLogin($visitor, $result->user, $input->bool('remember'), $request),
        };
    }

    #[Get('/login/two-factor', name: 'login.two-factor')]
    public function twoFactorForm(Visitor $visitor): Response
    {
        if ($this->pendingTwoFactorUser($visitor) === null) {
            $this->flash($this->t('auth.two_factor_expired'), 'error');
            return $this->redirectTo('login');
        }
        return $this->render('auth/two-factor');
    }

    #[Post('/login/two-factor', name: 'login.two-factor.submit')]
    public function twoFactor(Request $request, Visitor $visitor): Response
    {
        $user = $this->pendingTwoFactorUser($visitor);
        if ($user === null) {
            $this->flash($this->t('auth.two_factor_expired'), 'error');
            return $this->redirectTo('login');
        }
        $input = $this->validate($request, ['code' => Field::text()->required()->max(32)]);

        $bucket = RateLimiter::bucket('2fa', (string) $user->id);
        // Counted before the check, so parallel guesses cannot pass it together.
        $wait = $this->limiter->consume($bucket, 5, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => $wait->seconds]));
        }
        $code = $input->string('code');
        if (!$this->twoFactor->verify($user, $code)) {
            // After the board's secret key changed, app codes cannot be checked; recovery codes still work.
            throw new ValidationException(['code' => $this->t(
                TwoFactorService::isAppCode($code) && !$this->twoFactor->appCodesCheckable($user) ? 'auth.two_factor_unreadable' : 'auth.two_factor_invalid',
            )]);
        }
        $this->limiter->clear($bucket);
        return $this->completeLogin(
            $visitor,
            $user,
            (bool) $visitor->session->get('two_factor_remember', false),
            $request,
            // A recovery code works once: the member should know how many are left.
            TwoFactorService::isAppCode($code) ? null : $this->t('auth.recovery_code_used', ['count' => $this->twoFactor->remainingRecoveryCodes($user->id)]),
        );
    }

    #[Post('/logout', name: 'logout')]
    public function logout(Request $request, Visitor $visitor): Response
    {
        $this->auth->logout($visitor->session, $request);
        $visitor->session->flash('toast', ['type' => 'success', 'message' => $this->t('auth.logged_out')]);
        return $this->redirectTo('home');
    }

    #[Get('/register', name: 'register')]
    public function registerForm(Request $request, Visitor $visitor): Response
    {
        if (!$visitor->isGuest) {
            return $this->redirectTo('home');
        }
        $this->rememberReturn($request, $visitor);
        $invitation = $this->signUp->invitation($visitor);
        return $this->render('auth/register', [
            'refusal' => $this->signUp->refusal($visitor, $invitation),
            'invitation' => $invitation,
            'openWithout' => $this->signUp->isOpenTo(null),
            'sparesApproval' => $this->signUp->sparesApproval($invitation),
            'formToken' => $this->check->formToken('register'),
            'minPassword' => $this->passwords->minLength,
            'legal' => $this->legal->current(),
            'powChallenge' => $this->check->enabled() ? $this->check->challenge() : '',
            'powBits' => RegistrationCheck::BITS,
            'checkQuestion' => $this->check->question(),
            'providers' => array_values(array_filter($this->providers->enabled(), static fn (Provider $p): bool => $p->allowRegistration)),
            // Applicants may tell the team about themselves.
            'noteMax' => $this->signUp->noteLength($invitation),
            ...$this->early->card($visitor, $this->signUp->firstState($invitation), $this->signUp->needsApproval($invitation)),
        ]);
    }

    #[Post('/register', name: 'register.submit')]
    public function register(Request $request, Visitor $visitor): Response
    {
        if (!$visitor->isGuest) {
            return $this->redirectTo('home');
        }
        $invitation = $this->signUp->invitation($visitor);
        $refusal = $this->signUp->refusal($visitor, $invitation);
        if ($refusal !== null) {
            throw new ValidationException(['username' => $refusal]);
        }

        // Bots: a hidden honeypot field must stay empty and the form must not be submitted instantly.
        if ($request->string('website') !== '' || !$this->check->isHumanForm('register', $request->string('_form'))) {
            throw new ValidationException(['username' => $this->t('validation.invalid')]);
        }
        $this->signUp->throttle($visitor, $invitation);
        if (!$this->check->passes($request->string('pow_challenge'), $request->string('pow'), $request->string('check_answer'))) {
            throw new ValidationException($this->check->question() !== ''
                ? ['check_answer' => $this->t('auth.check_answer_wrong'), 'pow' => $this->t('auth.check_failed')]
                : ['pow' => $this->t('auth.check_failed')]);
        }

        $input = $this->validate($request, [
            'username' => Field::text()->required()->max(50),
            'email' => Field::email()->required(),
            'password' => Field::secret()->required()->max(4096),
            'password_confirmation' => Field::secret()->required()->confirmedBy('password'),
            'note' => Field::textarea()->max(RegistrationQueue::NOTE_MAX),
        ]);
        $this->signUp->assertAcceptable($request, $input->string('email'));
        $user = $this->signUp->create($visitor, $input->string('username'), $input->string('email'), $input->string('password'), $input->string('note'), $invitation, timezone: $request->string('timezone'));
        // Only a member who can take part right away goes back to where they came from.
        return $this->redirect($this->landing->signIn($visitor->session, $user, $request, $this->signUp->welcome($user), onward: $user->state === UserState::Valid));
    }

    #[Get('/password/forgot', name: 'password.forgot')]
    public function forgotForm(): Response
    {
        return $this->render('auth/forgot');
    }

    #[Post('/password/forgot', name: 'password.forgot.submit')]
    public function forgot(Request $request): Response
    {
        $input = $this->validate($request, ['email' => Field::email()->required()]);
        // Per network (an IPv6 /64 counts as one address) and per address.
        $wait = $this->limiter->hit(RateLimiter::bucket('password-reset', IpAddress::subnet($request->ip())), 5, Duration::fromHours(1))
            ?? $this->limiter->hit(RateLimiter::bucket('password-reset-email', EmailConfirmation::canonical($input->string('email'))), 3, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }

        $user = $this->users->findByLogin($input->string('email'));
        if ($user !== null && $user->state !== UserState::Disabled) {
            $token = $this->tokens->issue($user->id, UserTokens::PASSWORD_RESET, Duration::fromHours(1), EmailConfirmation::canonical($user->email));
            // Sent after the response, in the member's language: the answer takes as long, and
            // looks the same, whether the address belongs to an account or not.
            SendMail::queue(
                $this->queue,
                $user->email,
                $user->username,
                $this->locales->forMember($user->locale),
                'emails.password_reset_subject',
                ['board' => $this->settings->string(Setting::BoardTitle)],
                'password_reset',
                ['name' => $user->username, 'url' => Runtime::address()->origin . $this->url('password.reset', ['token' => $token])],
                timezone: $user->timezone,
            );
        }
        // Identical response whether or not the address exists (no account enumeration).
        $this->flash($this->t('auth.forgot_sent'));
        return $this->redirectTo('login');
    }

    #[Get('/password/reset/{token:token}', name: 'password.reset')]
    public function resetForm(Visitor $visitor, string $token): Response
    {
        $pending = $this->tokens->peek($token, UserTokens::PASSWORD_RESET);
        $user = $pending !== null ? $this->users->find($pending['user_id']) : null;
        return $this->render('auth/reset', [
            'token' => $token,
            'valid' => $pending !== null && $user !== null && EmailConfirmation::sentTo($pending['payload'], $user->email),
            'minPassword' => $this->passwords->minLength,
            ...$this->early->card($visitor),
        ]);
    }

    #[Post('/password/reset/{token:token}', name: 'password.reset.submit')]
    public function reset(Request $request, Visitor $visitor, string $token): Response
    {
        $input = $this->validate($request, [
            'password' => Field::secret()->required()->max(4096),
            'password_confirmation' => Field::secret()->required()->confirmedBy('password'),
        ]);
        $pending = $this->tokens->peek($token, UserTokens::PASSWORD_RESET);
        $user = $pending !== null ? $this->users->find($pending['user_id']) : null;
        // A link sent to an address the account no longer has is worth nothing.
        if ($pending === null || $user === null || !EmailConfirmation::sentTo($pending['payload'], $user->email)) {
            throw new ValidationException(['password' => $this->t('auth.reset_invalid')]);
        }

        $this->userService->changePassword($user, $input->string('password'));
        $used = $this->tokens->consume($token, UserTokens::PASSWORD_RESET);
        if ($used === null) {
            throw new ValidationException(['password' => $this->t('auth.reset_invalid')]);
        }
        // Receiving the link proves the member receives mail at their address.
        $held = $user->emailConfirmedAt === 0 ? $this->publisher->holdBack($user->id) : 0;
        $cleaned = $this->recovery->addressProven($user, byReset: true);
        $texts = $this->signUp->addressProven($user)->after(new EarlyOutcome(failed: $held));
        $user = $this->users->find($user->id) ?? $user;
        $this->auth->logoutOtherDevices($user, $visitor->session, $request);
        $done = $this->t($cleaned ? 'auth.reset_done_cleaned' : 'auth.reset_done');
        if ($user->hasTwoFactor || $user->state === UserState::Disabled) {
            $this->flash($this->t('auth.reset_done_sign_in'));
            return $this->redirectTo('login');
        }
        // The reset link just proved the address: an alert to it would tell the member nothing new.
        return $this->redirect($this->landing->signIn($visitor->session, $user, $request, $done, report: false, before: $texts));
    }

    #[Get('/account/verify-email/{token:token}', name: 'account.verify-email')]
    public function verifyEmail(Visitor $visitor, string $token): Response
    {
        $user = $this->confirmation->confirm($token);
        if ($user === null) {
            $this->flash($this->t('auth.email_verify_invalid'), 'error');
            return $this->redirectTo('home');
        }
        $this->recovery->addressProven($user, byReset: false);
        $texts = $this->signUp->addressProven($user);
        $message = $this->t('auth.email_verified');
        // The link often opens in another browser than the one the member signed up in.
        return $this->redirect($visitor->id === $user->id
            ? $this->landing->show($visitor->session, $texts, $message)
            : $this->landing->showElsewhere($visitor, $texts, $message));
    }

    #[Post('/account/resend-verification', name: 'account.resend-verification', middleware: [RequireMember::class])]
    public function resendVerification(Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        // Also for an address that did not work for a while: the link that arrives shows that it does again.
        if ($user->state === UserState::EmailPending || !$user->hasConfirmedEmail || $user->emailUnreachableAt > 0) {
            $wait = $this->limiter->hit(RateLimiter::bucket('verify-resend', (string) $user->id), 3, Duration::fromHours(1));
            if ($wait !== null) {
                throw new TooManyRequestsException($wait);
            }
            $this->confirmation->send($user);
            $this->flash($this->t('auth.verification_resent'));
        }
        return $user->state === UserState::EmailPending ? $this->redirectTo('home') : $this->redirectTo('account.security');
    }

    #[Post('/theme', name: 'theme.set')]
    public function theme(Request $request, Visitor $visitor): Response
    {
        $theme = $request->string('theme');
        if (in_array($theme, ['auto', 'light', 'dark'], true)) {
            if ($visitor->isGuest) {
                $visitor->session->set('theme', Visitor::storedTheme($theme));
            } else {
                $this->users->update($visitor->id, ['theme' => Visitor::storedTheme($theme)]);
            }
        }
        return $request->wantsJson() ? $this->json(['theme' => $theme]) : $this->backToReferer($request);
    }

    #[Post('/language', name: 'language.set')]
    public function language(Request $request, Visitor $visitor): Response
    {
        $locale = $request->string('locale');
        if (!in_array($locale, $this->locales->available(), true)) {
            throw new BadRequestException();
        }
        if ($visitor->isGuest) {
            $visitor->session->set('locale', $locale);
        } else {
            $this->users->update($visitor->id, ['locale' => $locale, 'locale_auto' => false]);
        }
        if ($request->wantsJson()) {
            return $this->json(['locale' => $locale]);
        }
        $response = $this->backToReferer($request);
        // From the list of the forums in one language to that of the other.
        if ($this->languages->ofPath(substr((string) $response->headers->get('Location'), strlen($request->directory))) !== null) {
            return $this->redirect($this->languages->has($locale) ? $this->url('forums.language', ['language' => Language::tag($locale)]) : \Inferno\View\forum_list_url());
        }
        return $response;
    }

    /**
     * Keeps the page a sign-in or registration link came from (?return=),
     * for after signing in, two-step verification, a passkey or a provider.
     */
    private function rememberReturn(Request $request, Visitor $visitor): void
    {
        $return = $this->safeReturn($request->string('return'));
        if ($return !== '' && strlen($return) <= LocalUrl::MAX_LENGTH) {
            $visitor->session->set(Landing::INTENDED, $return);
        }
    }

    /** Back to the page the form was sent from (same site only), else the forum index. */
    private function backToReferer(Request $request): Response
    {
        $referer = \Uri\Rfc3986\Uri::parse((string) $request->header('referer'));
        $target = null;
        if ($referer !== null && $referer->getHost() === $request->uri->getHost() && $referer->getPort() === $request->uri->getPort()) {
            $query = $referer->getQuery();
            $target = ($referer->getPath() ?: '/') . ($query !== null && $query !== '' ? '?' . $query : '');
        }
        return $this->safeRedirect($target, $this->url('home'));
    }

    private function beginTwoFactor(Visitor $visitor, ?User $user, bool $remember): Response
    {
        \assert($user !== null);
        $this->auth->awaitSecondFactor($visitor->session, $user, $remember);
        return $this->redirectTo('login.two-factor');
    }

    private function pendingTwoFactorUser(Visitor $visitor): ?User
    {
        $userId = Value::int($visitor->session->get('two_factor_user'));
        $started = Value::int($visitor->session->get('two_factor_started'));
        if ($userId === 0 || $this->clock->timestamp() - $started > self::TWO_FACTOR_WINDOW) {
            return null;
        }
        $user = $this->users->find($userId);
        return $user !== null && $user->hasTwoFactor ? $user : null;
    }

    private function completeLogin(Visitor $visitor, ?User $user, bool $remember, Request $request, ?string $message = null): Response
    {
        \assert($user !== null);
        return $this->redirect($this->landing->signIn(
            $visitor->session,
            $user,
            $request,
            $message ?? $this->t('auth.logged_in', ['name' => $user->username]),
            $remember,
        ));
    }
}
