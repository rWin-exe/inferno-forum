<?php

declare(strict_types=1);

namespace Inferno\Admin;

use Inferno\Auth\Authenticator;
use Inferno\Auth\EmailConfirmation;
use Inferno\Auth\UserTokens;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Moderation\RegistrationQueue;
use Inferno\Permission\Permission;
use Inferno\User\JoinNotifier;
use Inferno\User\SystemGroup;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserService;
use Inferno\User\UserState;
use Inferno\View\Runtime;

/**
 * Changes accounts, for the Admin control panel and the REST API. The
 * caller checks that the visitor may manage members.
 */
final readonly class MemberEditor
{
    public function __construct(
        private Connection $db,
        private UserRepository $users,
        private UserService $userService,
        private Authenticator $auth,
        private UserTokens $tokens,
        private PrivilegeGuard $guard,
        private JoinNotifier $joins,
        private RegistrationQueue $registrations,
        private AdminLog $log,
    ) {
    }

    /**
     * @throws ValidationException|ForbiddenException
     */
    public function update(Visitor $visitor, User $member, MemberChange $change): void
    {
        $this->guard->assertCanManage($visitor, $member);
        $translator = Runtime::translator();
        $state = $change->state ?? $member->state;
        if ($member->id === $visitor->id && $state !== UserState::Valid) {
            throw new ValidationException(['state' => $translator->get('admin.cannot_disable_self')]);
        }
        $primary = $change->primaryGroup ?? $member->primaryGroupId;
        if ($primary === SystemGroup::Guest->value || $this->db->scalar('SELECT 1 FROM user_groups WHERE id = ?', [$primary]) === null) {
            throw new ValidationException(['primary_group_id' => $translator->get('validation.invalid')]);
        }
        if ($change->email !== null && $this->users->emailTaken($change->email, $member->id)) {
            throw new ValidationException(['email' => $translator->get('auth.email_taken')]);
        }
        $secondary = $change->secondaryGroups === null
            ? array_values(array_diff($member->groupIds, [$member->primaryGroupId]))
            : array_values(array_diff($this->db->ints('SELECT id FROM user_groups WHERE id IN (?)', [$change->secondaryGroups]), [SystemGroup::Guest->value]));
        $this->guard->assertCanAssignGroups($visitor, [$primary, ...$secondary]);
        if ($member->id === $visitor->id && !$this->guard->keepsOwnAccess($visitor, Permission::AdminMembers, [$primary, ...$secondary])) {
            throw new ValidationException(['primary_group_id' => $translator->get('admin.would_lock_you_out')]);
        }

        $before = $this->logState($member->id);
        if ($change->username !== null && $change->username !== $member->username) {
            $this->userService->rename($member, $change->username, $visitor->id);
        }
        if ($change->password !== null) {
            $this->userService->changePassword($member, $change->password);
            $this->auth->logoutEverywhere($member->id);
        }
        $email = $change->email ?? $member->email;
        $this->users->update($member->id, ['email' => $email, 'state' => $state->value, 'custom_title' => $change->customTitle ?? $member->customTitle]);
        if (EmailConfirmation::canonical($email) !== EmailConfirmation::canonical($member->email)) {
            // The member has not proved they receive mail at the new address; links sent to the old one stop working.
            $this->users->update($member->id, ['email_confirmed_at' => 0, 'email_unreachable_at' => 0, 'email_bounce' => '']);
            $this->tokens->revokeAll($member->id, UserTokens::PASSWORD_RESET);
            $this->tokens->revokeAll($member->id, UserTokens::EMAIL_VERIFY);
        }
        $this->users->setGroups($member->id, $primary, $secondary);
        if ($state === UserState::Valid && in_array($member->state, [UserState::EmailPending, UserState::Moderated], true)) {
            // Approved (or confirmed by an administrator): the account becomes active for the first time.
            $texts = $this->joins->joined($member);
            if ($member->state === UserState::Moderated) {
                $this->registrations->approvedElsewhere($member, $texts);
            }
        }
        if ($state === UserState::Disabled) {
            $this->auth->logoutEverywhere($member->id);
        }

        $changes = Changes::between($before, $this->logState($member->id));
        if ($change->password !== null) {
            $changes[] = Changes::one('password', null, null);
        }
        if ($changes !== []) {
            $this->log->record($visitor, 'member_update', 'user', $member->id, changes: $changes, label: $change->username ?? $member->username);
        }
    }

    /**
     * The account as the admin log compares it: what an administrator can
     * change, with groups by title. The e-mail address is compared but never
     * stored (see Changes).
     *
     * @return array<string, mixed>
     */
    private function logState(int $id): array
    {
        $row = $this->db->first(
            'SELECT u.username, u.email, u.state, u.custom_title, g.title AS primary_group FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id WHERE u.id = ?',
            [$id],
        ) ?? [];
        return [...$row, 'secondary_groups' => $this->db->strings('SELECT g.title FROM user_group_members m JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? ORDER BY g.title', [$id])];
    }
}
