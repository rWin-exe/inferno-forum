<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\MemberChange;
use Inferno\Admin\MemberEditor;
use Inferno\Admin\MemberSearch;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Auth\Authenticator;
use Inferno\Auth\TwoFactorService;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Mail\MailLog;
use Inferno\Moderation\BanService;
use Inferno\Moderation\ModerationLog;
use Inferno\Permission\Permission;
use Inferno\Privacy\AccountEraser;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\User\UsernameHistory;
use Inferno\Validation\Field;

#[RouteGroup(prefix: '/admin/members', name: 'admin.members', middleware: [RequireAdmin::class])]
final class MemberAdminController extends Controller
{
    public function __construct(
        private readonly Connection $db,
        private readonly UserRepository $users,
        private readonly TwoFactorService $twoFactor,
        private readonly Authenticator $auth,
        private readonly ModerationLog $moderationLog,
        private readonly AdminLog $log,
        private readonly PrivilegeGuard $guard,
        private readonly BanService $bans,
        private readonly AccountEraser $eraser,
        private readonly UsernameHistory $names,
        private readonly MemberSearch $search,
        private readonly MemberEditor $editor,
    ) {
    }

    #[Get('', name: '')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $search = mb_substr(trim($request->string('q')), 0, 100);
        $state = $request->string('state');
        $page = $request->page();
        ['total' => $total, 'members' => $members] = $this->search->find($search, $state, $page, 40);

        return $this->render('admin/members/index', [
            'section' => 'members',
            'members' => $members,
            'search' => $search,
            'state' => $state,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / 40)),
            'total' => $total,
        ]);
    }

    #[Get('/{id:int}', name: '.edit')]
    public function edit(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $member = $this->users->find($id) ?? $this->notFound();
        return $this->render('admin/members/edit', [
            'section' => 'members',
            'member' => $member,
            'groups' => $this->db->pairs('SELECT id, title FROM user_groups WHERE id <> ? ORDER BY display_priority DESC, id', [SystemGroup::Guest->value]),
            'ban' => $this->db->first('SELECT * FROM bans WHERE user_id = ?', [$id]),
            'logins' => $this->db->select('SELECT ip, success, reason, created_at FROM login_log WHERE user_id = ? ORDER BY created_at DESC LIMIT 10', [$id]),
            'formerNames' => $this->names->forUser($id),
            'deletionRefusal' => $member->id === $visitor->id ? $this->t('privacy.refused_staff') : $this->eraser->refusal($member),
            'deletionDueAt' => $this->eraser->dueAt($member),
            'canResetTwoFactor' => $this->guard->isFullAdministrator($visitor) && $member->id !== $visitor->id,
        ]);
    }

    #[Post('/{id:int}', name: '.update')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $member = $this->users->find($id) ?? $this->notFound();
        $this->guard->assertCanManage($visitor, $member);
        $input = $this->validate($request, [
            'username' => Field::text()->required()->max(50),
            'email' => Field::email()->required(),
            'state' => Field::choice(array_map(static fn (UserState $s): string => $s->value, UserState::cases()))->required(),
            'primary_group_id' => Field::int()->required()->min(2),
            'secondary_groups' => Field::intList(),
            'custom_title' => Field::text()->max(100),
            'password' => Field::secret()->max(4096),
        ]);
        $this->editor->update($visitor, $member, new MemberChange(
            username: $input->string('username'),
            email: $input->string('email'),
            state: UserState::from($input->string('state')),
            primaryGroup: $input->int('primary_group_id'),
            secondaryGroups: $input->ints('secondary_groups'),
            customTitle: $input->string('custom_title'),
            password: $input->string('password') !== '' ? $input->string('password') : null,
        ));
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('admin.members.edit', ['id' => $member->id]);
    }

    #[Post('/{id:int}/ban', name: '.ban')]
    public function ban(Request $request, Visitor $visitor, int $id): Response
    {
        if (!$visitor->can(Permission::ModBanMembers) && !$visitor->can(Permission::AdminMembers)) {
            $visitor->authorize(Permission::ModBanMembers);
        }
        $member = $this->users->find($id) ?? $this->notFound();
        $this->guard->assertCanManage($visitor, $member);
        if ($request->bool('lift')) {
            $this->bans->lift($visitor, $member);
            $this->log->record($visitor, 'member_unban', 'user', $member->id, label: $member->username);
            $this->flash($this->t('moderation.unbanned'));
        } else {
            if ($member->id === $visitor->id || $member->isStaff) {
                throw new ValidationException(['reason' => $this->t('admin.cannot_ban_staff')]);
            }
            $days = clamp($request->int('days'), 0, 3650);
            $this->bans->ban($visitor, $member, $days, $request->string('reason'));
            $this->log->record($visitor, 'member_ban', 'user', $member->id, ['days' => $days], label: $member->username);
            $this->flash($this->t('moderation.banned'));
        }
        return $this->redirectTo('admin.members.edit', ['id' => $member->id]);
    }

    /**
     * Deletes the account straight away. The administrator types the member's
     * name to confirm; content is kept or removed as the privacy setting says.
     */
    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $member = $this->users->find($id) ?? $this->notFound();
        $this->guard->assertCanManage($visitor, $member);
        $refusal = $member->id === $visitor->id ? $this->t('privacy.refused_staff') : $this->eraser->refusal($member);
        if ($refusal !== null) {
            throw new ValidationException(['confirm_username' => $refusal]);
        }
        if ($request->string('confirm_username') !== $member->username) {
            throw new ValidationException(['confirm_username' => $this->t('admin.delete_member_mismatch')]);
        }
        $this->eraser->erase($member);
        $this->log->record($visitor, 'member_delete', 'user', $member->id);
        $this->flash($this->t('admin.member_deleted'));
        return $this->redirectTo('admin.members');
    }

    /** The member says their address works again: notifications go there once more. */
    #[Post('/{id:int}/reachable', name: '.reachable')]
    public function reachable(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $member = $this->users->find($id) ?? $this->notFound();
        if ($member->emailUnreachableAt > 0) {
            MailLog::reachable($this->db, $member->id);
            $this->log->record($visitor, 'member_reachable', 'user', $member->id, label: $member->username);
        }
        $this->flash($this->t('mail.reachable_done', ['name' => $member->username]));
        return $this->redirectTo('admin.members.edit', ['id' => $member->id]);
    }

    #[Post('/{id:int}/reset-two-factor', name: '.reset-2fa')]
    public function resetTwoFactor(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $member = $this->users->find($id) ?? $this->notFound();
        // Turning a second factor off is the last step of taking over an account: only
        // full administrators may, and never for themselves (they use their recovery codes).
        if (!$this->guard->isFullAdministrator($visitor)) {
            throw new ForbiddenException($this->t('admin.full_admin_only'));
        }
        if ($member->id === $visitor->id) {
            $this->flash($this->t('admin.cannot_reset_own_two_factor'), 'error');
            return $this->redirectTo('admin.members.edit', ['id' => $member->id]);
        }
        $this->twoFactor->disable($member);
        // Whoever had the account until now is signed out, wherever they were.
        $this->auth->logoutEverywhere($member->id);
        $this->log->record($visitor, 'member_reset_2fa', 'user', $member->id, label: $member->username);
        $this->moderationLog->record($visitor, 'member_reset_2fa', 'user', $member->id, $member->username, $member->id);
        $this->flash($this->t('admin.two_factor_reset_done', ['name' => $member->username]));
        return $this->redirectTo('admin.members.edit', ['id' => $member->id]);
    }
}
