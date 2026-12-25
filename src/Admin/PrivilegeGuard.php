<?php

declare(strict_types=1);

namespace Inferno\Admin;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Permission\StaffRights;
use Inferno\User\SystemGroup;
use Inferno\User\User;
use Inferno\View\Runtime;

/**
 * Keeps delegated administration from escalating.
 *
 * Admin CP rights can be granted one by one ("manage members", "manage
 * groups", …), but each of those could otherwise be turned into every other
 * right: by joining a staff group, by granting staff rights to a group one
 * belongs to, or by taking over a staff member's account (password, e-mail,
 * two-step verification).
 *
 * Staff groups are the Administrators group, groups marked as staff, and
 * groups that hold any staff right (moderating forums, handling reports,
 * warnings and bans, or administering the board), globally or in a forum.
 * Only full administrators — members of the Administrators system group —
 * may assign staff groups, change them, grant staff rights, or manage the
 * accounts of staff members.
 */
final readonly class PrivilegeGuard
{
    public function __construct(private Connection $db, private PermissionService $permissions)
    {
    }

    public function isFullAdministrator(Visitor $visitor): bool
    {
        return $visitor->isFullAdministrator();
    }

    /**
     * Whether the administrator keeps their way back in after a change to
     * their own groups or to a group's permissions: the Admin CP and the
     * right they are using. Nobody locks themselves out by a slip; boards
     * where it happened anyway use `bin/inferno admin:grant`.
     *
     * @param list<int>|null $groupIds the administrator's groups after the change (null: unchanged)
     * @param array<string, PermissionValue|null>|null $replacement new board-wide entries of $groupId
     */
    public function keepsOwnAccess(Visitor $visitor, Permission $using, ?array $groupIds = null, int $groupId = 0, ?array $replacement = null): bool
    {
        $after = $this->permissions->globalRightsOf($groupIds ?? $visitor->user->groupIds ?? [], $groupId, $replacement);
        return $after->has(Permission::AdminAccess) && $after->has($using);
    }

    /**
     * Staff groups: the Administrators group, groups marked as staff, and
     * groups granted any staff right, globally or in any forum.
     *
     * @return list<int>
     */
    public function privilegedGroupIds(): array
    {
        $granted = $this->db->ints(
            'SELECT DISTINCT group_id FROM permission_entries WHERE permission IN (?) AND value = ?',
            [array_map(static fn (Permission $p): string => $p->value, StaffRights::permissions()), PermissionValue::Allow->value],
        );
        $marked = $this->db->ints('SELECT id FROM user_groups WHERE is_staff = ?', [true]);
        return array_values(array_unique([SystemGroup::Administrator->value, ...$granted, ...$marked]));
    }

    public function isPrivilegedGroup(int $groupId): bool
    {
        return in_array($groupId, $this->privilegedGroupIds(), true);
    }

    /**
     * Groups that members may get into without an administrator deciding each
     * time, by a promotion, by joining or through a group's leader: neither
     * one of the board's own groups nor one with any staff right.
     *
     * @return array<int, string> id => title
     */
    public function ordinaryGroups(): array
    {
        $excluded = [
            SystemGroup::Guest->value, SystemGroup::Registered->value, SystemGroup::Administrator->value, SystemGroup::Moderator->value,
            ...$this->privilegedGroupIds(),
            // Also rights this version does not know, such as those of a newer one.
            ...$this->db->ints(
                "SELECT DISTINCT group_id FROM permission_entries WHERE value = 1 AND (permission LIKE 'moderation.%' OR permission LIKE 'forum_mod.%' OR permission LIKE 'admin.%')",
            ),
        ];
        return array_map(strval(...), $this->db->intPairs(
            'SELECT id, title FROM user_groups WHERE is_staff = 0 AND id NOT IN (?) ORDER BY display_priority DESC, title',
            [array_values(array_unique($excluded))],
        ));
    }

    /**
     * Delegated administrators may edit ordinary groups, but not staff
     * groups, and not so that a group becomes one.
     *
     * @throws ForbiddenException
     */
    public function assertCanEditGroup(Visitor $visitor, ?int $groupId, bool $markedAsStaff): void
    {
        if (!$this->isFullAdministrator($visitor) && ($markedAsStaff || ($groupId !== null && $this->isPrivilegedGroup($groupId)))) {
            throw new ForbiddenException(Runtime::translator()->get('admin.full_admin_only'));
        }
    }

    public function isPrivileged(User $user): bool
    {
        return array_intersect($user->groupIds, $this->privilegedGroupIds()) !== [];
    }

    /**
     * @throws ForbiddenException when a delegated administrator targets an account with Admin CP rights
     */
    public function assertCanManage(Visitor $visitor, User $target): void
    {
        if (!$this->isFullAdministrator($visitor) && $this->isPrivileged($target)) {
            throw new ForbiddenException(Runtime::translator()->get('admin.full_admin_only'));
        }
    }

    /**
     * @param list<int> $groupIds
     * @throws ValidationException when a delegated administrator assigns an administrative group
     */
    public function assertCanAssignGroups(Visitor $visitor, array $groupIds): void
    {
        if (!$this->isFullAdministrator($visitor) && array_intersect($groupIds, $this->privilegedGroupIds()) !== []) {
            throw new ValidationException(['primary_group_id' => Runtime::translator()->get('admin.full_admin_only')]);
        }
    }

    /**
     * Delegated administrators may edit the permissions of ordinary groups,
     * globally or in a forum, but neither those of staff groups nor any
     * staff right.
     *
     * @param array<string, PermissionValue|null> $values permission => new value
     * @param array<string, PermissionValue|null> $current permission => stored value
     * @throws ForbiddenException
     */
    public function assertCanSetGroupPermissions(Visitor $visitor, int $groupId, array $values, array $current): void
    {
        if ($this->isFullAdministrator($visitor)) {
            return;
        }
        $changesStaffRights = array_any(
            StaffRights::permissions(),
            static fn (Permission $p): bool => ($values[$p->value] ?? null) !== ($current[$p->value] ?? null),
        );
        if ($changesStaffRights || $this->isPrivilegedGroup($groupId)) {
            throw new ForbiddenException(Runtime::translator()->get('admin.full_admin_only'));
        }
    }
}
