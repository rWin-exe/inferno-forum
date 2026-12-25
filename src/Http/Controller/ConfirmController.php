<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\EmailConfirmation;
use Inferno\Auth\PasskeyService;
use Inferno\Auth\PasswordConfirmation;
use Inferno\Auth\RecentConfirmation;
use Inferno\Auth\TwoFactorService;
use Inferno\Auth\UserTokens;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\LocalUrl;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\RateLimiter;
use Inferno\Security\WebAuthn\WebAuthnException;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Logger;
use Inferno\Support\Token;
use Inferno\Support\Value;
use Inferno\User\User;
use Inferno\Validation\Field;
use Inferno\View\Runtime;
use Time\Duration;

/**
 * "Confirm it's you": the page the Admin control panel and account changes
 * lead to when the member signed in or confirmed longer ago than the board
 * allows. A member confirms with their password, a code from their
 * authenticator app, a passkey, or (an account without a password) a link
 * sent to their e-mail address that works in this browser only.
 */
final class ConfirmController extends Controller
{
    private const string LINK_NONCE = 'confirm_link_nonce';

    public function __construct(
        private readonly RecentConfirmation $confirmation,
        private readonly PasswordConfirmation $password,
        private readonly TwoFactorService $twoFactor,
        private readonly PasskeyService $passkeys,
        private readonly UserTokens $tokens,
        private readonly RateLimiter $limiter,
        private readonly JobQueue $queue,
        private readonly LocaleNegotiator $locales,
        private readonly Settings $settings,
        private readonly Logger $logger,
    ) {
    }

    #[Get('/confirm', name: 'confirm', middleware: [RequireMember::class])]
    public function form(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $return = self::returnTarget($request->string('return'));
        if ($this->confirmation->isFresh($visitor->session, $user->id)) {
            return $this->safeRedirect($return, $this->url('account'));
        }
        return $this->render('auth/confirm', [
            'return' => $return ?? '',
            'resend' => $request->bool('resend'),
            'hasPassword' => $user->hasPassword(),
            'hasCode' => $user->hasTwoFactor,
            'hasPasskeys' => $this->passkeys->relyingParty()->supported() && $this->passkeys->forUser($user->id) !== [],
            // A link by e-mail only for accounts without a password: with one, it would be a weaker second way in.
            'canEmail' => !$user->hasPassword() && $user->hasConfirmedEmail,
            'linkSent' => $request->bool('sent'),
            'minutes' => $this->settings->int(Setting::ConfirmationMinutes),
        ]);
    }

    #[Post('/confirm', name: 'confirm.submit', middleware: [RequireMember::class])]
    public function confirm(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $return = self::returnTarget($request->string('return'));
        $old = ['return' => $return ?? ''];
        if ($request->string('method') === 'code') {
            $input = $this->validate($request, ['code' => Field::text()->required()->max(32)]);
            $this->checkCode($user, $input->string('code'), $old);
        } else {
            $input = $this->validate($request, ['password' => Field::secret()->required()]);
            $this->password->confirm($user, $input->string('password'), 'password', $old);
        }
        $this->confirmation->confirmed($visitor->session, $user->id);
        return $this->safeRedirect($return, $this->url('account'));
    }

    #[Post('/confirm/passkey/options', name: 'confirm.passkey.options', middleware: [RequireMember::class])]
    public function passkeyOptions(Visitor $visitor): Response
    {
        return $this->json(['publicKey' => $this->passkeys->loginOptions($visitor->session)]);
    }

    #[Post('/confirm/passkey', name: 'confirm.passkey', middleware: [RequireMember::class])]
    public function passkey(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $bucket = RateLimiter::bucket('confirm:passkey', (string) $user->id);
        $wait = $this->limiter->consume($bucket, 20, Duration::fromMinutes(15));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => max(1, $wait->seconds)]));
        }
        $credential = $request->input('credential');
        try {
            $owner = $this->passkeys->authenticate($visitor->session, is_array($credential) ? $credential : []);
        } catch (WebAuthnException $e) {
            $this->logger->info('Passkey confirmation refused: ' . $e->getMessage(), ['user_id' => $user->id]);
            return $this->json(['error' => $this->t('passkeys.login_failed')], 422);
        }
        // Someone else's passkey proves nothing about this account.
        if ($owner->id !== $user->id) {
            return $this->json(['error' => $this->t('confirm.not_your_passkey')], 422);
        }
        $this->limiter->refund($bucket);
        $this->confirmation->confirmed($visitor->session, $user->id);
        return $this->json(['redirect' => self::returnTarget($request->string('return')) ?? $this->url('account')]);
    }

    #[Post('/confirm/email', name: 'confirm.email', middleware: [RequireMember::class])]
    public function sendLink(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $return = self::returnTarget($request->string('return'));
        if ($user->hasPassword() || !$user->hasConfirmedEmail) {
            $this->notFound();
        }
        $wait = $this->limiter->consume(RateLimiter::bucket('confirm:email', (string) $user->id), 3, Duration::fromMinutes(15));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => max(1, $wait->seconds)]));
        }
        // The link works only together with this browser's session: a copy of the e-mail alone opens nothing.
        $nonce = Token::generate();
        $visitor->session->set(self::LINK_NONCE, $nonce);
        $token = $this->tokens->issue($user->id, UserTokens::CONFIRM, Duration::fromMinutes(15), Token::hash($nonce) . '|' . ($return ?? '') . '|' . EmailConfirmation::canonical($user->email));
        SendMail::queue(
            $this->queue,
            $user->email,
            $user->username,
            $this->locales->forMember($user->locale),
            'emails.confirm_subject',
            ['board' => $this->settings->string(Setting::BoardTitle)],
            'confirm',
            ['name' => $user->username, 'url' => Runtime::address()->origin . $this->url('confirm.email.verify', ['token' => $token])],
            timezone: $user->timezone,
        );
        return $this->redirectTo('confirm', [], ['return' => $return, 'sent' => 1]);
    }

    #[Get('/confirm/email/{token:token}', name: 'confirm.email.verify', middleware: [RequireMember::class])]
    public function verifyLink(Visitor $visitor, string $token): Response
    {
        $user = $visitor->requireMember();
        $data = $this->tokens->peek($token, UserTokens::CONFIRM);
        $parts = explode('|', $data['payload'] ?? '', 3);
        $nonce = Value::string($visitor->session->get(self::LINK_NONCE));
        $valid = $data !== null && count($parts) === 3 && $data['user_id'] === $user->id && $nonce !== ''
            && hash_equals($parts[0], Token::hash($nonce)) && $parts[2] === EmailConfirmation::canonical($user->email);
        if (!$valid || $this->tokens->consume($token, UserTokens::CONFIRM) === null) {
            $this->flash($this->t('confirm.link_invalid'), 'error');
            return $this->redirectTo('confirm', [], ['return' => self::returnTarget($parts[1] ?? '')]);
        }
        $visitor->session->remove(self::LINK_NONCE);
        $this->confirmation->confirmed($visitor->session, $user->id);
        return $this->safeRedirect(self::returnTarget($parts[1]), $this->url('account'));
    }

    /**
     * @param array<string, mixed> $old
     */
    private function checkCode(User $user, string $code, array $old): void
    {
        // Recovery codes are kept for signing in without the app: only the app's codes confirm here.
        if (!$user->hasTwoFactor || !TwoFactorService::isAppCode($code)) {
            throw new ValidationException(['code' => $this->t('auth.two_factor_invalid')], $old);
        }
        $bucket = RateLimiter::bucket('2fa', (string) $user->id);
        $wait = $this->limiter->consume($bucket, 5, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => max(1, $wait->seconds)]));
        }
        if (!$this->twoFactor->verify($user, $code)) {
            throw new ValidationException(['code' => $this->t($this->twoFactor->appCodesCheckable($user) ? 'auth.two_factor_invalid' : 'auth.two_factor_unreadable')], $old);
        }
        $this->limiter->clear($bucket);
    }

    /** A path on this site to go back to, never the confirmation page itself. */
    private static function returnTarget(string $target): ?string
    {
        $directory = Runtime::address()->path;
        $local = LocalUrl::from($target, $directory);
        return $local !== '' && strlen($local) <= LocalUrl::MAX_LENGTH && !str_starts_with($local, $directory . '/confirm') ? $local : null;
    }
}
