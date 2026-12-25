<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\Validation\Field;

/**
 * API keys. A key acts as a member, so creating one is like being given
 * that member's account: only full administrators may do it.
 */
#[RouteGroup(prefix: '/admin/api-keys', name: 'admin.api-keys', middleware: [RequireAdmin::class])]
final class ApiKeyController extends Controller
{
    public function __construct(
        private readonly ApiKeys $keys,
        private readonly UserRepository $users,
        private readonly PrivilegeGuard $privileges,
        private readonly AdminLog $log,
        private readonly Clock $clock,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $this->authorize($visitor);
        return $this->page(null);
    }

    #[Post('', name: '.create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $this->authorize($visitor);
        $input = $this->validate($request, [
            'name' => Field::text()->required()->max(100),
            'username' => Field::text()->required()->max(50),
            'expires_days' => Field::int()->min(0)->max(3650)->default(0),
        ]);
        $member = $this->users->findByUsername($input->string('username'));
        $errors = [];
        if ($member === null || $member->state !== UserState::Valid) {
            $errors['username'] = $this->t('api.admin_member_unknown');
        }
        $scopes = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): ?ApiScope => is_string($value) ? ApiScope::tryFrom($value) : null,
            is_array($request->body['scopes'] ?? null) ? $request->body['scopes'] : [],
        )), SORT_REGULAR));
        if ($scopes === []) {
            $errors['scopes'] = $this->t('api.admin_scopes_required');
        }
        if ($errors !== [] || $member === null) {
            throw new ValidationException($errors);
        }
        $days = $input->int('expires_days');
        [$key, $id] = $this->keys->create($input->string('name'), $member->id, $scopes, $days > 0 ? $this->clock->timestamp() + $days * 86_400 : 0, $visitor->id);
        $this->log->record($visitor, 'api_key_create', 'api_key', $id, ['member' => $member->username, 'scopes' => implode(', ', array_map(static fn (ApiScope $s): string => $s->value, $scopes))], label: $input->string('name'));
        // Shown once, on this page; only its hash is stored.
        return $this->page($key);
    }

    #[Post('/{id:int}/revoke', name: '.revoke')]
    public function revoke(Visitor $visitor, int $id): Response
    {
        $this->authorize($visitor);
        $key = $this->keys->find($id) ?? $this->notFound();
        $this->keys->revoke($key->id);
        $this->log->record($visitor, 'api_key_revoke', 'api_key', $key->id, label: $key->name);
        $this->flash($this->t('api.admin_revoked'));
        return $this->redirectTo('admin.api-keys');
    }

    private function page(?string $newKey): Response
    {
        return $this->render('admin/api-keys', [
            'section' => 'api-keys',
            'keys' => $this->keys->all(),
            'newKey' => $newKey,
            'scopes' => ApiScope::cases(),
            'now' => $this->clock->timestamp(),
        ]);
    }

    private function authorize(Visitor $visitor): void
    {
        $visitor->authorize(Permission::AdminMembers);
        if (!$this->privileges->isFullAdministrator($visitor)) {
            throw new ForbiddenException($this->t('api.admin_full_admins'));
        }
    }
}
