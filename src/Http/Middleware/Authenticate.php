<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Api\ApiKeys;
use Inferno\Auth\Authenticator;
use Inferno\Auth\SignInAlerts;
use Inferno\Auth\ViewAs;
use Inferno\Auth\Visitor;
use Inferno\Forum\LanguageSections;
use Inferno\Http\Handler;
use Inferno\Http\Middleware;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\LocaleNegotiator;
use Inferno\I18n\Translator;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Container;
use Inferno\Permission\PermissionService;
use Inferno\Permission\StaffRights;
use Inferno\Session\Session;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\View\Engine;
use Inferno\View\Runtime;
use Override;

/**
 * Resolves the visitor (session member or remember-me cookie) and the
 * permissions in effect. Members who are banned, unconfirmed or awaiting
 * approval browse with guest permissions until their state changes. Where
 * the board requires two-step verification for staff, the staff rights of a
 * member without it wait until it is set up.
 */
final readonly class Authenticate implements Middleware
{
    public function __construct(
        private UserRepository $users,
        private Authenticator $authenticator,
        private PermissionService $permissions,
        private Container $container,
        private Engine $view,
        private Translator $translator,
        private Settings $settings,
        private LocaleNegotiator $locales,
        private LanguageSections $sections,
        private ApiKeys $apiKeys,
        private Clock $clock,
        private SignInAlerts $signIns,
        private ViewAs $viewAs,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $session = $request->attribute('session');
        \assert($session instanceof Session);

        $apiKey = null;
        if ($request->isApi()) {
            // Only the key counts; cookies are ignored. Controllers decide what a missing key means.
            $token = $request->bearerToken();
            $apiKey = $token !== null ? $this->apiKeys->findByToken($token) : null;
            $apiKey = $apiKey !== null && $apiKey->isUsable($this->clock->timestamp()) ? $apiKey : null;
            $user = $apiKey !== null ? $this->users->findWithPermissions($apiKey->userId) : null;
            $request = $request->withAttribute('api_key', $user !== null ? $apiKey : null);
        } else {
            $user = $request->isEmbedded() ? null : $this->resolveUser($session, $request);
        }
        // Signed in without the cookie that names the browser: it gets one, once.
        $browserCookie = $user !== null && $apiKey === null ? $this->signIns->seen($user, $request) : null;
        $permissions = $user !== null && $user->state === UserState::Valid && !$user->isBanned && $user->permissions !== null
            ? $user->permissions
            : $this->permissions->forGuests();

        $waiting = false;
        if ($user !== null && !$user->hasTwoFactor && StaffRights::heldIn($permissions) && $this->settings->bool(Setting::StaffTwoStep)) {
            // Staff rights wait until the account is protected by a second step.
            $permissions = StaffRights::withheldFrom($permissions);
            $waiting = true;
        }

        // An administrator looking at the board as a group or guests see it gets their rights, and as guests, no account.
        $viewingAs = null;
        $looking = $user !== null && $apiKey === null ? $this->viewAs->current($session, $user->id, $permissions) : null;
        if ($looking !== null) {
            $viewingAs = $looking['label'];
            if ($looking['groups'] === []) {
                $user = null;
                $permissions = $this->permissions->forGuests();
            } else {
                $permissions = $this->permissions->load($this->permissions->combinationIdFor($looking['groups']));
            }
            $waiting = false;
        }

        $visitor = new Visitor($user, $permissions, $session, $request->ip(), $waiting, $viewingAs);
        $this->container->instance(Visitor::class, $visitor);
        $this->view->share('visitor', $visitor);
        $this->view->share('theme', $visitor->theme($this->settings->string(Setting::DefaultTheme)));
        Runtime::setTimezone($user->timezone ?? $this->settings->string(Setting::DefaultTimezone));
        $locale = $this->locales->resolve($user, $session, $request);
        $locale = $this->sections->enter($request, $user, $permissions, $locale, $this->locales->picked($session) !== null);
        $this->translator->setLocale($locale);
        if ($user !== null && $user->localeAuto && $user->locale !== $locale && $request->isSafeMethod() && !$request->isApi() && !$request->wantsJson()) {
            // E-mails and push messages are written in the language of the browser last used.
            $this->users->update($user->id, ['locale' => $locale]);
        }

        $response = $next->handle($request->withAttribute('visitor', $visitor));

        foreach ($this->authenticator->pendingCookies() as $cookie) {
            $response->withCookie($cookie);
        }
        if ($browserCookie !== null) {
            $response->withCookie($browserCookie);
        }
        return $response;
    }

    private function resolveUser(Session $session, Request $request): ?User
    {
        if ($session->userId() > 0) {
            $user = $this->users->findWithPermissions($session->userId());
            if ($user !== null && $user->state !== UserState::Disabled && $this->authenticator->sessionIsValidFor($session, $user)) {
                return $user;
            }
            // Account gone, disabled, or password changed elsewhere.
            $session->invalidate();
            return null;
        }
        return $this->authenticator->resumeFromCookie($session, $request);
    }
}
