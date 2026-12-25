<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Alert\AlertType;
use Inferno\Api\ApiKeys;
use Inferno\Auth\Authenticator;
use Inferno\Auth\EmailConfirmation;
use Inferno\Auth\Oidc\Identities;
use Inferno\Auth\Oidc\Provider;
use Inferno\Auth\Oidc\Providers;
use Inferno\Auth\PasskeyService;
use Inferno\Auth\PasswordConfirmation;
use Inferno\Auth\SignInAlerts;
use Inferno\Auth\TwoFactorService;
use Inferno\Auth\UserTokens;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\LanguageSections;
use Inferno\Forum\MessageRenderer;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\PostingService;
use Inferno\Forum\ReadTracker;
use Inferno\Forum\TagService;
use Inferno\Forum\ThreadRepository;
use Inferno\Forum\WatchService;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Middleware\RequireRecentConfirmation;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Kernel\Clock;
use Inferno\Member\Birthdays;
use Inferno\Moderation\StaffAlerts;
use Inferno\Permission\Permission;
use Inferno\Permission\StaffRights;
use Inferno\Profile\ProfileFieldService;
use Inferno\Push\PushKeys;
use Inferno\Push\PushService;
use Inferno\Push\PushSubscriptions;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Security\ContentFilter;
use Inferno\Security\RateLimiter;
use Inferno\Session\SessionStore;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\QrCode;
use Inferno\Support\TimeZones;
use Inferno\Support\Token;
use Inferno\Support\Value;
use Inferno\User\AvatarService;
use Inferno\User\Birthday;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserService;
use Inferno\User\UserState;
use Inferno\User\UsernameHistory;
use Inferno\Validation\Field;
use Inferno\View\Runtime;
use Inferno\View\SafeHtml;
use Time\Duration;

use function Inferno\View\bytes;
use function Inferno\View\absolute_route;
use function Inferno\View\date_only;

#[RouteGroup(prefix: '/account', name: 'account', middleware: [RequireMember::class])]
final class AccountController extends Controller
{
    /** What the forms say for a language or time zone that follows the browser. */
    private const string AUTOMATIC = 'auto';

    public function __construct(
        private readonly UserRepository $users,
        private readonly UserService $userService,
        private readonly PasswordConfirmation $password,
        private readonly AvatarService $avatars,
        private readonly Authenticator $auth,
        private readonly TwoFactorService $twoFactor,
        private readonly SessionStore $sessions,
        private readonly WatchService $watches,
        private readonly ThreadRepository $threads,
        private readonly ReadTracker $reads,
        private readonly MessageRenderer $renderer,
        private readonly Settings $settings,
        private readonly Connection $db,
        private readonly LocaleNegotiator $locales,
        private readonly NodeRepository $nodes,
        private readonly LanguageSections $languages,
        private readonly ContentFilter $filter,
        private readonly PasskeyService $passkeys,
        private readonly Clock $clock,
        private readonly TagService $tags,
        private readonly PushService $push,
        private readonly PushKeys $pushKeys,
        private readonly PushSubscriptions $pushSubscriptions,
        private readonly SignInAlerts $signIns,
        private readonly EmailConfirmation $confirmation,
        private readonly RateLimiter $limiter,
        private readonly UserTokens $tokens,
        private readonly UsernameHistory $names,
        private readonly StaffAlerts $staffAlerts,
        private readonly ApiKeys $apiKeys,
        private readonly ProfileFieldService $fields,
        private readonly Birthdays $birthdays,
        private readonly \Inferno\Forum\ForumIgnores $forumIgnores,
        private readonly Providers $oidcProviders,
        private readonly Identities $identities,
        private readonly JobQueue $queue,
    ) {
    }

    #[Get('', name: '')]
    public function profile(Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        return $this->render('account/profile', [
            'user' => $user,
            'section' => 'profile',
            'nextNameChange' => $this->names->nextChangeAt($user->id),
            'formerNames' => $this->names->forUser($user->id),
            'nameChangeDays' => $this->settings->int(Setting::UsernameChangeDays),
            'formerNameDays' => $this->settings->int(Setting::FormerNameDays),
            'profileFields' => $this->fields->all(),
            'fieldValues' => $this->fields->valuesOf($user->id),
        ]);
    }

    #[Post('/username', name: '.username', middleware: [RequireRecentConfirmation::class])]
    public function changeUsername(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $visitor->authorize(Permission::ChangeUsername);
        $input = $this->validate($request, [
            'username' => Field::text()->required()->max(50),
        ]);
        $wait = $this->limiter->hit(RateLimiter::bucket('username-change', (string) $user->id), 10, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => $wait->seconds]));
        }
        $next = $this->names->nextChangeAt($user->id);
        if ($next > 0) {
            throw new ValidationException(['username' => $this->t('account.username_wait', ['date' => date_only($next)])]);
        }
        $this->userService->rename($user, $input->string('username'), $user->id, byMember: true);
        $this->flash($this->t('account.username_changed', ['name' => $this->users->find($user->id)->username ?? $input->string('username')]));
        return $this->redirectTo('account', fragment: 'change-username');
    }

    #[Post('')]
    public function saveProfile(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $visitor->authorize(Permission::EditProfile);
        $wait = $this->limiter->hit(RateLimiter::bucket('profile-save', (string) $user->id), 30, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => max(1, $wait->seconds)]));
        }
        $fieldInput = [];
        foreach ($this->fields->all() as $field) {
            $fieldInput[$field->inputName()] = $request->string($field->inputName());
        }
        // Mistakes in the profile fields are shown together with those in the fields above them.
        try {
            $fieldValues = $this->fields->validate($fieldInput);
            $fieldErrors = [];
        } catch (ValidationException $e) {
            $fieldValues = [];
            $fieldErrors = $e->errors;
        }
        $birthday = Birthday::fromInput(
            $request->string('birth_day'),
            $request->string('birth_month'),
            $request->string('birth_year'),
            $this->clock->now()->setTimezone(Runtime::timezone()),
        );
        if (is_string($birthday)) {
            $fieldErrors = ['birthday' => $this->t($birthday)] + $fieldErrors;
        }
        try {
            $input = $this->validate($request, [
                'location' => Field::text()->max(100),
                'website' => Field::url(),
                'about' => Field::textarea()->max(5000),
                'signature' => Field::textarea()->max(500),
                'custom_title' => Field::text()->max(100),
            ]);
        } catch (ValidationException $e) {
            throw new ValidationException($e->errors + $fieldErrors, $e->input);
        }
        if ($fieldErrors !== []) {
            throw new ValidationException($fieldErrors);
        }

        $values = ['location' => $input->string('location'), 'website' => $input->string('website'), 'about' => $input->string('about')];
        $birthday = $birthday instanceof Birthday ? $birthday : null;
        $values += Birthday::columns($birthday);
        if ($visitor->can(Permission::UseSignature)) {
            $signature = $input->string('signature') === '' ? null : $this->renderer->render($input->string('signature'), inline: true, allowImages: false);
            // A signature shows under every post: brand-new members, whose posts with links wait
            // for approval, cannot put links there either (the classic spam signature).
            if ($signature !== null && $user->messageCount < PostingService::NEW_MEMBER_MESSAGES && !$visitor->can(Permission::BypassFloodCheck)
                && $signature->linkCount > ($user->signature === '' ? 0 : $this->renderer->render($user->signature, inline: true, allowImages: false)->linkCount)) {
                throw new ValidationException(['signature' => $this->t('account.signature_links_newcomer', ['count' => PostingService::NEW_MEMBER_MESSAGES])], $input->all());
            }
            $values['signature'] = $input->string('signature');
            $values['signature_html'] = $signature->html ?? '';
            $values['signature_render_version'] = $this->renderer->version();
        }
        if ($visitor->can(Permission::CustomTitle)) {
            $values['custom_title'] = $input->string('custom_title');
        }
        $this->users->update($user->id, $values);
        $this->fields->store($user->id, $fieldValues);
        if ($birthday?->iso() !== $user->birthday?->iso()) {
            $this->birthdays->forget();
        }
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('account');
    }

    #[Post('/avatar', name: '.avatar')]
    public function avatar(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $visitor->authorize(Permission::UploadAvatar);
        if ($request->bool('delete')) {
            $this->avatars->delete($user);
        } else {
            $file = $request->file('avatar');
            $error = $file === null ? 'account.avatar_invalid' : $this->avatars->upload($user, $file);
            if ($error !== null) {
                throw new ValidationException(['avatar' => $this->t($error, ['max' => bytes(AvatarService::largest())])]);
            }
        }
        $this->flash($this->t('account.avatar_saved'));
        return $this->redirectTo('account');
    }

    #[Get('/preferences', name: '.preferences')]
    public function preferences(Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $push = $this->push->enabled();
        $forums = $this->nodes->tree()->visibleTo($visitor->permissions);
        return $this->render('account/preferences', [
            'user' => $user,
            'section' => 'preferences',
            'timezones' => TimeZones::options(),
            'alertTypes' => AlertType::optional(),
            'pushEnabled' => $push,
            'pushKey' => $push ? $this->pushKeys->applicationServerKey() : '',
            'pushDevices' => $push ? $this->pushSubscriptions->forUser($user->id) : [],
            'staffEmailChoices' => $this->staffAlerts->choices($user->id),
            'missedMailDays' => $this->settings->int(Setting::MissedMailDays),
            'forumLanguages' => array_intersect_key($this->languages->choices(), array_flip($this->languages->among($forums))),
            'forumLanguagesShown' => $this->languages->shown($forums),
        ]);
    }

    #[Post('/preferences')]
    public function savePreferences(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $input = $this->validate($request, [
            'theme' => Field::choice(['board', 'auto', 'light', 'dark'])->required(),
            'locale' => Field::choice([self::AUTOMATIC, ...$this->locales->available()])->required(),
            'timezone' => Field::choice([self::AUTOMATIC, ...TimeZones::names()])->required(),
            'auto_watch' => Field::bool(),
            'email_on_watch' => Field::bool(),
            'show_online' => Field::bool(),
            'allow_conversations' => Field::bool(),
            'show_signatures' => Field::bool(),
            'profile_posts_from' => Field::choice(['members', 'followed', 'nobody'])->default('members'),
        ]);
        $localeAuto = $input->string('locale') === self::AUTOMATIC;
        $locale = $localeAuto ? $this->locales->fromBrowser($request) ?? $this->locales->forMember($user->locale) : $input->string('locale');
        $timezoneAuto = $input->string('timezone') === self::AUTOMATIC;
        $this->users->update($user->id, [
            ...$input->all(),
            'theme' => Visitor::storedTheme($input->string('theme')),
            'locale' => $locale,
            'locale_auto' => $localeAuto,
            // The page's script adds the browser's time zone to the form.
            'timezone' => $timezoneAuto ? TimeZones::known($request->string('browser_timezone')) ?? $user->timezone : $input->string('timezone'),
            'timezone_auto' => $timezoneAuto,
            ...$this->forumLanguages($request, $visitor, $locale),
        ]);
        // Confirm in the language the member has just chosen.
        Runtime::translator()->setLocale($locale);
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('account.preferences');
    }

    /**
     * The languages of forums the member ticked. Those that go with the
     * interface are no choice: the lists then change along with it.
     *
     * @param string $locale the language of the interface from now on
     * @return array{forum_languages?: ?string}
     */
    private function forumLanguages(Request $request, Visitor $visitor, string $locale): array
    {
        $forums = $this->nodes->tree()->visibleTo($visitor->permissions);
        $chosen = array_values(array_intersect($this->languages->among($forums), Value::strings($request->input('forum_languages'))));
        if (!$request->bool('forum_languages_asked') || $chosen === $this->languages->shown($forums)) {
            return [];
        }
        return ['forum_languages' => $chosen === $this->languages->goingWith($locale, $forums) ? null : implode(',', $chosen)];
    }

    /** Told by the page's script when the browser of a member whose account follows it is in another time zone. */
    #[Post('/timezone', name: '.timezone')]
    public function timezone(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $zone = TimeZones::known($request->string('timezone')) ?? throw new ValidationException(['timezone' => $this->t('validation.invalid')]);
        if (!$user->timezoneAuto) {
            return $this->json(['timezone' => $user->timezone]);
        }
        if ($zone !== $user->timezone) {
            $this->users->update($user->id, ['timezone' => $zone]);
        }
        return $this->json(['timezone' => $zone]);
    }

    #[Post('/notifications', name: '.notifications')]
    public function saveNotifications(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $input = $this->validate($request, ['email_frequency' => Field::choice(['instant', 'daily', 'weekly', 'never'])->required()]);
        $wanted = array_filter((array) $request->input('alerts', []), is_string(...));
        $off = array_values(array_diff(array_map(static fn (AlertType $type): string => $type->value, AlertType::optional()), $wanted));
        $this->users->update($user->id, [
            'email_frequency' => $input->string('email_frequency'),
            'alerts_off' => implode(',', $off),
            // Not asked for where the board sends none: what was chosen before stays.
            'missed_email' => $this->settings->int(Setting::MissedMailDays) > 0 ? $request->bool('missed_email') : $user->missedEmail,
            // A summary covers what happened since the choice, not everything before it.
            'digest_sent_at' => $input->string('email_frequency') !== $user->emailFrequency ? $this->clock->timestamp() : $user->digestSentAt,
        ]);
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('account.preferences', fragment: 'notifications');
    }

    /** The staff e-mails a member asks for, among those whose work they may do. */
    #[Post('/staff-emails', name: '.staff_emails')]
    public function saveStaffEmails(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $choices = $this->staffAlerts->choices($user->id);
        $wanted = array_values(array_intersect($choices, array_filter((array) $request->input('staff_emails', []), is_string(...))));
        $this->users->update($user->id, ['staff_emails' => implode(',', $wanted)]);
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('account.preferences', fragment: 'staff-emails');
    }

    #[Get('/security', name: '.security', middleware: [RequireRecentConfirmation::class])]
    public function security(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $currentHash = Token::hash($visitor->session->token);
        return $this->render('account/security', [
            'user' => $user,
            'section' => 'security',
            'sessions' => array_map(
                static fn (array $s): array => [...$s, 'current' => hash_equals((string) $s['id'], $currentHash)],
                $this->sessions->forUser($user->id),
            ),
            'logins' => $this->db->select('SELECT ip, user_agent, success, reason, created_at FROM login_log WHERE user_id = ? ORDER BY created_at DESC LIMIT 15', [$user->id]),
            'recoveryCodesLeft' => $user->hasTwoFactor ? $this->twoFactor->remainingRecoveryCodes($user->id) : 0,
            'passkeys' => $this->passkeys->forUser($user->id),
            'passkeysSupported' => $this->passkeys->relyingParty()->supported(),
            'browsers' => $this->signIns->forUser($user->id, $request),
            'signInProviders' => $this->signInProviders($user),
            // Keys that act as the member, theirs or the team's.
            'apiKeyCount' => $this->apiKeys->activeCount($user->id),
        ]);
    }

    /**
     * Sends a member without a password (one who signs in through a provider,
     * or came from an imported forum) a link to set one.
     */
    #[Post('/security/password-link', name: '.password-link', middleware: [RequireRecentConfirmation::class])]
    public function passwordLink(Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        if ($user->hasPassword()) {
            return $this->redirectTo('account.security');
        }
        $wait = $this->limiter->hit(RateLimiter::bucket('password-reset-email', EmailConfirmation::canonical($user->email)), 3, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => max(1, $wait->seconds)]));
        }
        $token = $this->tokens->issue($user->id, UserTokens::PASSWORD_RESET, Duration::fromHours(1), EmailConfirmation::canonical($user->email));
        SendMail::queue(
            $this->queue,
            $user->email,
            $user->username,
            $this->locales->forMember($user->locale),
            'emails.password_set_subject',
            ['board' => $this->settings->string(Setting::BoardTitle)],
            'password_set',
            ['name' => $user->username, 'url' => absolute_route('password.reset', ['token' => $token])],
            timezone: $user->timezone,
        );
        $this->flash($this->t('account.password_link_sent', ['email' => $user->email]));
        return $this->redirectTo('account.security', fragment: 'change-password');
    }

    /**
     * The providers a member can connect, and those they did connect (also
     * ones that were switched off since, so they can be disconnected).
     *
     * @return list<array{provider: Provider, identity: array{provider_id: int, email: string, created_at: int, last_used_at: int}|null}>
     */
    private function signInProviders(User $user): array
    {
        $identities = array_column($this->identities->forUser($user->id), null, 'provider_id');
        $list = [];
        foreach ($this->oidcProviders->all() as $provider) {
            if ($provider->enabled || isset($identities[$provider->id])) {
                $list[] = ['provider' => $provider, 'identity' => $identities[$provider->id] ?? null];
            }
        }
        return $list;
    }

    #[Post('/security/sign-in-alerts', name: '.sign-in-alerts', middleware: [RequireRecentConfirmation::class])]
    public function saveSignInAlerts(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $this->users->update($user->id, ['sign_in_alerts' => $request->bool('sign_in_alerts')]);
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('account.security', fragment: 'browsers');
    }

    #[Post('/security/password', name: '.password', middleware: [RequireRecentConfirmation::class])]
    public function changePassword(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $input = $this->validate($request, [
            'current_password' => Field::secret()->required(),
            'password' => Field::secret()->required()->max(4096),
            'password_confirmation' => Field::secret()->required()->confirmedBy('password'),
        ]);
        $this->password->confirm($user, $input->string('current_password'));
        $this->userService->changePassword($user, $input->string('password'));
        $this->auth->logoutOtherDevices($user, $visitor->session, $request);
        $this->flash($this->t('account.password_changed'));
        return $this->redirectTo('account.security');
    }

    #[Post('/security/email', name: '.email', middleware: [RequireRecentConfirmation::class])]
    public function changeEmail(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $input = $this->validate($request, [
            'email' => Field::email()->required(),
        ]);
        $wait = $this->limiter->hit(RateLimiter::bucket('email-change', (string) $user->id), 10, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => $wait->seconds]));
        }
        if ($this->users->emailTaken($input->string('email'), $user->id)) {
            throw new ValidationException(['email' => $this->t('auth.email_taken')]);
        }
        if ($this->filter->isEmailBlocked($input->string('email'))) {
            throw new ValidationException(['email' => $this->t('auth.email_domain_blocked')]);
        }
        if (mb_strtolower($input->string('email')) === mb_strtolower($user->email)) {
            $this->flash($this->t('common.saved'));
            return $this->redirectTo('account.security');
        }

        // Where the board confirms addresses, the new one counts as the member's once the
        // link sent to it is opened; the account stays active meanwhile.
        $confirm = $this->settings->bool(Setting::EmailVerification);
        // The new address is not proved yet, whatever the board asks for.
        $this->users->update($user->id, [
            'email' => $input->string('email'),
            'email_verified_at' => $confirm ? 0 : $this->clock->timestamp(),
            'email_confirmed_at' => 0,
            // What came back from the old address says nothing about the new one.
            'email_unreachable_at' => 0,
            'email_bounce' => '',
        ]);
        // Links sent to the old address stop working.
        $this->tokens->revokeAll($user->id, UserTokens::PASSWORD_RESET);
        if ($user->hasConfirmedEmail) {
            $this->confirmation->notifyPrevious($user, $input->string('email'));
        }
        if ($confirm) {
            $this->confirmation->send($this->users->find($user->id) ?? $user);
            $this->flash($this->t('account.email_changed_confirm', ['email' => $input->string('email')]));
        } else {
            $this->flash($this->t('account.email_changed'));
        }
        return $this->redirectTo('account.security');
    }

    #[Post('/security/sessions/revoke', name: '.sessions.revoke', middleware: [RequireRecentConfirmation::class])]
    public function revokeSession(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $id = $request->string('session');
        if ($request->bool('all')) {
            $this->auth->logoutOtherDevices($user, $visitor->session, $request);
        } elseif (preg_match('/^[a-f0-9]{64}$/', $id) === 1 && !hash_equals($id, Token::hash($visitor->session->token))) {
            $this->sessions->destroyById($user->id, $id);
        }
        $this->flash($this->t('account.sessions_revoked'));
        return $this->redirectTo('account.security');
    }

    #[Get('/two-factor', name: '.two-factor', middleware: [RequireRecentConfirmation::class])]
    public function twoFactor(Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $data = [
            'user' => $user,
            'section' => 'security',
            'codes' => $visitor->session->pull('recovery_codes'),
            'requiredForStaff' => $this->twoStepRequiredFor($visitor),
            'recoveryCodesLeft' => $user->hasTwoFactor ? $this->twoFactor->remainingRecoveryCodes($user->id) : 0,
        ];
        if (!$user->hasTwoFactor && $user->state->isActive()) {
            $secret = Value::string($visitor->session->get('pending_totp_secret'));
            if ($secret === '') {
                $secret = $this->twoFactor->newSecret();
                $visitor->session->set('pending_totp_secret', $secret);
            }
            $uri = $this->twoFactor->provisioningUri($secret, $user, $this->settings->string(Setting::BoardTitle));
            $data += [
                'secret' => trim(chunk_split($secret, 4, ' ')),
                'qr' => new SafeHtml(QrCode::svg($uri, 'M', $this->t('account.two_factor_qr_label'))),
                'uri' => $uri,
            ];
        }
        return $this->render('account/two-factor', $data);
    }

    #[Post('/two-factor', name: '.two-factor.update', middleware: [RequireRecentConfirmation::class])]
    public function updateTwoFactor(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $action = $request->string('action');

        if ($action === 'enable' && !$user->hasTwoFactor) {
            $this->assertActive($user);
            // A taken-over session alone cannot put its own device in charge: the page needs a recent confirmation.
            $secret = Value::string($visitor->session->get('pending_totp_secret'));
            $codes = $secret !== '' ? $this->twoFactor->enable($user, $secret, $request->string('code')) : null;
            if ($codes === null) {
                throw new ValidationException(['code' => $this->t('auth.two_factor_invalid')]);
            }
            $visitor->session->remove('pending_totp_secret');
            $visitor->session->set('recovery_codes', $codes);
            // From now on, signing in takes the second step: sessions that skipped it end.
            $this->auth->logoutOtherDevices($user, $visitor->session, $request);
            $this->flash($this->t('account.two_factor_enabled'));
        } elseif (in_array($action, ['disable', 'regenerate'], true) && $user->hasTwoFactor) {
            if ($action === 'disable' && $this->twoStepRequiredFor($visitor)) {
                $this->flash($this->t('account.two_factor_required_for_staff'), 'error');
                return $this->redirectTo('account.two-factor');
            }
            // Besides a recent confirmation, both need what two-step verification is about: a current code.
            $this->confirmSecondFactor($user, $request->string('code'));
            if ($action === 'disable') {
                $this->twoFactor->disable($user);
                $this->flash($this->t('account.two_factor_disabled'));
            } else {
                $visitor->session->set('recovery_codes', $this->twoFactor->regenerateRecoveryCodes($user->id));
                $this->flash($this->t('account.recovery_regenerated'));
            }
        }
        return $this->redirectTo('account.two-factor');
    }

    /**
     * Checks a code from the member's authenticator app, or one of their
     * recovery codes, counted like the second step of signing in.
     *
     * @throws ValidationException|TooManyRequestsException
     */
    private function confirmSecondFactor(User $user, string $code): void
    {
        $bucket = RateLimiter::bucket('2fa', (string) $user->id);
        $wait = $this->limiter->consume($bucket, 5, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => max(1, $wait->seconds)]));
        }
        if (!$this->twoFactor->verify($user, $code)) {
            throw new ValidationException(['code' => $this->t(
                TwoFactorService::isAppCode($code) && !$this->twoFactor->appCodesCheckable($user) ? 'auth.two_factor_unreadable' : 'auth.two_factor_invalid',
            )]);
        }
        $this->limiter->clear($bucket);
    }

    /**
     * New ways into the account (an authenticator app, a passkey) wait until
     * it is active: until then, it may belong to someone who registered with
     * an address that is not theirs.
     *
     * @throws ForbiddenException
     */
    private function assertActive(User $user): void
    {
        if ($user->state !== UserState::Valid) {
            throw new ForbiddenException($this->t('account.setup_after_activation'));
        }
    }

    /** Whether the board requires two-step verification for this member's staff rights. */
    private function twoStepRequiredFor(Visitor $visitor): bool
    {
        return $this->settings->bool(Setting::StaffTwoStep) && StaffRights::heldIn($visitor->permissions);
    }

    #[Get('/watched', name: '.watched')]
    public function watched(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $page = $request->page();
        $ids = $this->watches->watchedThreadIds($user->id, 30, ($page - 1) * 30);
        $rows = $ids === [] ? [] : $this->db->select('SELECT * FROM threads WHERE id IN (?) ORDER BY last_post_at DESC', [$ids]);
        return $this->render('account/watched', [
            'user' => $user,
            'section' => 'watched',
            'threads' => $this->threads->hydrate($rows, $user->id, $this->reads->cutoff($user)),
            'page' => $page,
            'pages' => max(1, (int) ceil($this->watches->countWatched($user->id) / 30)),
            'perPage' => $this->settings->int(Setting::PostsPerPage),
            'forums' => $this->watchedForums($user->id),
            // Forums the member can no longer see are not named.
            'ignoredForums' => array_values(array_filter(
                array_map($this->nodes->find(...), $this->forumIgnores->own($user->id)),
                static fn (?\Inferno\Forum\Node $node): bool => $node !== null && $visitor->can(Permission::ViewNode, $node->id),
            )),
            'followedTags' => $this->tags->followedBy($user->id),
        ]);
    }

    /**
     * @return list<array{node: \Inferno\Forum\Node, notify_on: string, email: bool}>
     */
    private function watchedForums(int $userId): array
    {
        $forums = [];
        foreach ($this->watches->watchedNodes($userId) as $nodeId => $watch) {
            $node = $this->nodes->find($nodeId);
            if ($node !== null) {
                $forums[] = ['node' => $node, ...$watch];
            }
        }
        return $forums;
    }
}
