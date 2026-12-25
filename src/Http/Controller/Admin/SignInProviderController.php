<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Oidc\ClientCheck;
use Inferno\Auth\Oidc\OidcException;
use Inferno\Auth\Oidc\OidcHttp;
use Inferno\Auth\Oidc\OidcService;
use Inferno\Auth\Oidc\Provider;
use Inferno\Auth\Oidc\ProviderKind;
use Inferno\Auth\Oidc\Providers;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Paths;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use SensitiveParameter;
use Uri\WhatWg\Url;

/**
 * Sign-in providers decide who may sign in as whom, so like webhooks and
 * API keys they are managed by full administrators only. What was entered is
 * tried when it is saved, so a mistyped address, client ID or secret shows
 * up here and not at a member's first sign-in: an OpenID Connect provider's
 * configuration is fetched, and GitHub and Discord are asked whether they
 * know the client. The client secret is never shown again; changing the
 * issuer or the client needs it entered anew, so a stored secret only ever
 * goes to the server it was issued by.
 */
#[RouteGroup(prefix: '/admin/sign-in', name: 'admin.sign-in', middleware: [RequireAdmin::class])]
final class SignInProviderController extends Controller
{
    private const array LOGGED = ['name', 'issuer', 'client_id', 'scopes', 'is_enabled', 'allow_registration', 'display_order'];

    public function __construct(
        private readonly Providers $providers,
        private readonly OidcService $oidc,
        private readonly OidcHttp $http,
        private readonly AdminLog $log,
        private readonly Paths $paths,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $this->authorize($visitor);
        return $this->render('admin/sign-in/index', [
            'section' => 'sign-in',
            'providers' => $this->providers->all(),
            'members' => $this->providers->memberCounts(),
            'kinds' => ProviderKind::cases(),
        ]);
    }

    /** How to register the board at the provider, and the form for what comes of it. */
    #[Get('/new/{kind:alpha}', name: '.new')]
    public function new(Visitor $visitor, string $kind): Response
    {
        $this->authorize($visitor);
        $kind = ProviderKind::tryFrom($kind) ?? $this->notFound();
        $existing = $this->providers->only($kind);
        if ($existing !== null) {
            return $this->redirectTo('admin.sign-in.edit', ['id' => $existing->id]);
        }
        return $this->render('admin/sign-in/new', [
            'section' => 'sign-in',
            'kind' => $kind,
            'callbackUrl' => $this->oidc->callbackUrl(),
            'settingsFile' => $this->paths->relative($this->paths->localConfig),
        ]);
    }

    #[Post('', name: '.create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $this->authorize($visitor);
        $kind = ProviderKind::tryFrom($request->string('kind', ProviderKind::OpenId->value)) ?? $this->notFound();
        $existing = $this->providers->only($kind);
        if ($existing !== null) {
            $this->flash($this->t('oidc.admin_exists', ['provider' => $existing->name]), 'error');
            return $this->redirectTo('admin.sign-in.edit', ['id' => $existing->id]);
        }
        [$values, $secret, $problem] = $this->input($request, $kind, null);
        $id = $this->providers->create($kind, $values, $secret ?? '');
        $this->log->record($visitor, 'sign_in_provider_create', 'sign_in_provider', $id, details: ['issuer' => $values['issuer']], label: $values['name']);
        $this->saved($this->t('oidc.admin_created', ['provider' => $values['name']]), $problem);
        return $this->redirectTo('admin.sign-in.edit', ['id' => $id]);
    }

    #[Get('/{id:int}', name: '.edit')]
    public function edit(Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $provider = $this->providers->find($id) ?? $this->notFound();
        return $this->render('admin/sign-in/edit', [
            'section' => 'sign-in',
            'provider' => $provider,
            'members' => $this->providers->memberCounts()[$provider->id] ?? 0,
            'secretReadable' => $this->providers->secret($provider) !== '',
            'callbackUrl' => $this->oidc->callbackUrl(),
            'settingsFile' => $this->paths->relative($this->paths->localConfig),
        ]);
    }

    #[Post('/{id:int}', name: '.update')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $provider = $this->providers->find($id) ?? $this->notFound();
        [$values, $secret, $problem] = $this->input($request, $provider->kind, $provider);
        $before = $this->log->snapshot('auth_providers', $provider->id);
        $this->providers->update($provider, $values, $secret);
        $changes = Changes::between($before, $this->log->snapshot('auth_providers', $provider->id), self::LOGGED);
        if ($secret !== null) {
            $changes[] = Changes::one('client_secret', null, null);
        }
        if ($changes !== []) {
            $this->log->record($visitor, 'sign_in_provider_update', 'sign_in_provider', $provider->id, changes: $changes, label: $values['name']);
        }
        $this->saved($this->t(match (true) {
            $values['issuer'] !== $provider->issuer => 'oidc.admin_saved_new_issuer',
            default => 'oidc.admin_saved',
        }), $problem);
        return $this->redirectTo('admin.sign-in.edit', ['id' => $provider->id]);
    }

    /** Asks the provider again and says what came back. */
    #[Post('/{id:int}/check', name: '.check')]
    public function check(Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $provider = $this->providers->find($id) ?? $this->notFound();
        if ($provider->kind !== ProviderKind::OpenId) {
            [$refusal, $problem] = $this->tryClient($provider->kind, $provider->name, $provider->clientId, $this->providers->secret($provider));
            $wrong = $refusal ?? $problem;
            $this->flash($wrong ?? $this->t('oidc.admin_client_ok', ['provider' => $provider->name]), $wrong === null ? 'success' : 'error');
            return $this->redirectTo('admin.sign-in.edit', ['id' => $provider->id]);
        }
        try {
            $keys = $this->oidc->check($provider->issuer);
            $this->flash($keys > 0 ? $this->t('oidc.admin_check_ok', ['count' => $keys]) : $this->t('oidc.admin_check_no_keys'));
        } catch (OidcException $e) {
            $this->flash($this->t('oidc.admin_check_failed', ['reason' => $e->getMessage()]), 'error');
        }
        return $this->redirectTo('admin.sign-in.edit', ['id' => $provider->id]);
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $provider = $this->providers->find($id) ?? $this->notFound();
        $this->providers->delete($provider->id);
        $this->log->record($visitor, 'sign_in_provider_delete', 'sign_in_provider', $provider->id, label: $provider->name);
        $this->flash($this->t('oidc.admin_deleted', ['provider' => $provider->name]));
        return $this->redirectTo('admin.sign-in');
    }

    /**
     * @return array{0: array{name: string, issuer: string, client_id: string, scopes: string, is_enabled: bool, allow_registration: bool, display_order: int}, 1: string|null, 2: string|null} the values, a new secret, and what the administrator should know although it could be saved
     */
    private function input(Request $request, ProviderKind $kind, ?Provider $provider): array
    {
        $fixed = $kind->metadata();
        $name = trim((string) preg_replace('/\s+/u', ' ', $request->string('name')));
        $issuer = $fixed !== null ? $fixed->issuer : rtrim(trim($request->string('issuer')), '/');
        $clientId = trim($request->string('client_id'));
        $secret = trim($request->string('client_secret'));
        $values = [
            'name' => $name,
            'issuer' => $issuer,
            'client_id' => $clientId,
            'scopes' => $fixed !== null ? $kind->scopes() : Providers::normalizeScopes($request->string('scopes', Providers::DEFAULT_SCOPES)),
            'is_enabled' => $request->bool('is_enabled'),
            'allow_registration' => $request->bool('allow_registration'),
            'display_order' => max(0, min(1000, $request->int('display_order'))),
        ];
        $old = [...$values, 'client_secret' => ''];

        $errors = [];
        if ($name === '' || mb_strlen($name) > Providers::NAME_MAX) {
            $errors['name'] = $this->t('oidc.admin_name_invalid', ['max' => Providers::NAME_MAX]);
        }
        if ($fixed === null && !$this->isIssuer($issuer)) {
            $errors['issuer'] = $this->t('oidc.admin_issuer_invalid');
        }
        if ($clientId === '' || strlen($clientId) > 300) {
            $errors['client_id'] = $this->t('oidc.admin_client_id_invalid');
        }
        if (strlen($secret) > 1000) {
            $errors['client_secret'] = $this->t('oidc.admin_secret_invalid');
        } elseif ($secret === '' && $provider === null) {
            $errors['client_secret'] = $this->t('oidc.admin_secret_required');
        } elseif ($secret === '' && ($issuer !== $provider->issuer || $clientId !== $provider->clientId)) {
            // The stored secret only ever goes to the server it was issued for.
            $errors['client_secret'] = $this->t('oidc.admin_secret_again');
        }
        $problem = null;
        if ($errors === [] && $fixed === null && ($provider === null || $issuer !== $provider->issuer)) {
            try {
                $this->oidc->discover($issuer, fresh: true)->authMethod();
            } catch (OidcException $e) {
                $errors['issuer'] = $this->t('oidc.admin_issuer_unreachable', ['reason' => $e->getMessage()]);
            }
        } elseif ($errors === [] && $fixed !== null && $secret !== '') {
            [$refusal, $problem] = $this->tryClient($kind, $name, $clientId, $secret);
            if ($refusal !== null) {
                $errors['client_secret'] = $refusal;
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors, $old);
        }
        return [$values, $secret !== '' ? $secret : null, $problem];
    }

    /**
     * Asks GitHub or Discord whether they know the board's client.
     *
     * @return array{string|null, string|null} why it cannot work like this, and what else is not as it should be
     */
    private function tryClient(ProviderKind $kind, string $name, string $clientId, #[SensitiveParameter] string $secret): array
    {
        try {
            return match ($this->oidc->checkClient($kind, $clientId, $secret)) {
                ClientCheck::Accepted => [null, null],
                ClientCheck::Refused => [$this->t('oidc.admin_client_refused', ['provider' => $name]), null],
                ClientCheck::RedirectUnknown => [null, $this->t('oidc.admin_client_redirect', ['provider' => $name])],
            };
        } catch (OidcException $e) {
            return [null, $this->t('oidc.admin_client_unchecked', ['provider' => $name, 'reason' => $e->getMessage()])];
        }
    }

    /** One message for both: that it was saved, and what still needs a look. */
    private function saved(string $message, ?string $problem): void
    {
        $this->flash($problem === null ? $message : $this->t('oidc.admin_saved') . ' ' . $problem, $problem === null ? 'success' : 'error');
    }

    /** An HTTPS address without credentials, query or fragment (HTTP only where private addresses are allowed). */
    private function isIssuer(string $issuer): bool
    {
        if (strlen($issuer) > 255 || preg_match('/[\x00-\x20\x7f]/', $issuer) === 1 || !$this->http->isUsableAddress($issuer)) {
            return false;
        }
        $url = Url::parse($issuer);
        return $url !== null && ($url->getQuery() ?? '') === '' && ($url->getFragment() ?? '') === '' && !str_contains($issuer, '?') && !str_contains($issuer, '#');
    }

    private function authorize(Visitor $visitor): void
    {
        $visitor->authorize(Permission::AdminSettings);
        if (!$visitor->isFullAdministrator()) {
            throw new ForbiddenException($this->t('oidc.admin_full_admins'));
        }
    }
}
