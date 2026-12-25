<?php

declare(strict_types=1);

namespace Inferno\Permission;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Value;
use Inferno\User\SystemGroup;
use Inferno\User\User;
use Inferno\User\UserState;

/**
 * Why a member, a group or guests may or may not do something, board-wide
 * or in one forum: the permission entries of each group at every level, as
 * the compiler weighs them, and what else holds a member back (a ban, an
 * address not yet confirmed, staff rights waiting for two-step
 * verification, posts held for approval).
 */
final readonly class PermissionExplainer
{
    public function __construct(
        private Connection $db,
        private Settings $settings,
        private Clock $clock,
        private PermissionCompiler $compiler = new PermissionCompiler(),
    ) {
    }

    /**
     * @param list<int> $groupIds
     */
    public function forGroups(array $groupIds, Permission $permission, int $nodeId = 0): PermissionTrace
    {
        $groupIds = array_values(array_unique($groupIds));
        $path = $permission->scope() === Scope::Node && $nodeId > 0 ? $this->path($nodeId) : [];
        $entries = [];
        foreach ($this->db->select(
            'SELECT group_id, node_id, permission, value FROM permission_entries WHERE group_id IN (?) AND node_id IN (?) AND permission IN (?)',
            [$groupIds === [] ? [0] : $groupIds, [0, ...$path], array_values(array_unique([$permission->value, Permission::ViewNode->value]))],
        ) as $row) {
            $entries[] = ['group_id' => Value::int($row['group_id']), 'node_id' => Value::int($row['node_id']), 'permission' => Value::string($row['permission']), 'value' => Value::int($row['value'])];
        }
        return $this->compiler->explain($groupIds, $entries, $permission, $path);
    }

    /**
     * The groups whose rights a member has: none of their own while the
     * account cannot use them (then those of guests).
     *
     * @return list<int>
     */
    public function groupsOf(User $member): array
    {
        if ($member->state !== UserState::Valid || $member->isBanned) {
            return [SystemGroup::Guest->value];
        }
        return $member->groupIds;
    }

    /**
     * What, besides the permission entries, decides for this member: each
     * an English-free key under "permissions." with its arguments.
     *
     * @return list<array{key: string, arguments: array<string, scalar>}>
     */
    public function conditions(User $member, Permission $permission): array
    {
        $now = $this->clock->timestamp();
        $conditions = [];
        if ($member->state !== UserState::Valid) {
            $conditions[] = ['key' => 'explain_state_' . $member->state->value, 'arguments' => []];
        }
        if ($member->isBanned) {
            $conditions[] = ['key' => 'explain_banned', 'arguments' => []];
        }
        if (in_array($permission, StaffRights::permissions(), true) && !$member->hasTwoFactor && $this->settings->bool(Setting::StaffTwoStep)) {
            $conditions[] = ['key' => 'explain_two_step', 'arguments' => []];
        }
        if (in_array($permission, [Permission::PostThread, Permission::PostReply], true)) {
            $hold = $this->db->scalar('SELECT expires_at FROM posting_holds WHERE user_id = ? AND (expires_at = 0 OR expires_at > ?)', [$member->id, $now]);
            if ($hold !== null) {
                $conditions[] = ['key' => 'explain_hold', 'arguments' => []];
            }
            $newcomer = $this->settings->int(Setting::NewMemberModeratedPosts);
            if ($newcomer > 0 && $member->messageCount < $newcomer) {
                $conditions[] = ['key' => 'explain_newcomer', 'arguments' => ['count' => $newcomer - $member->messageCount]];
            }
        }
        if ($permission === Permission::PostReply) {
            $bans = Value::int($this->db->scalar('SELECT COUNT(*) FROM thread_reply_bans WHERE user_id = ? AND (expires_at = 0 OR expires_at > ?)', [$member->id, $now]));
            if ($bans > 0) {
                $conditions[] = ['key' => 'explain_reply_bans', 'arguments' => ['count' => $bans]];
            }
        }
        return $conditions;
    }

    /**
     * The forums from the top level down to this one.
     *
     * @return list<int>
     */
    public function path(int $nodeId): array
    {
        $parents = [];
        foreach ($this->db->select('SELECT id, parent_id FROM nodes') as $row) {
            $parents[Value::int($row['id'])] = Value::int($row['parent_id']);
        }
        $path = [];
        for ($id = $nodeId; $id > 0 && isset($parents[$id]) && !in_array($id, $path, true); $id = $parents[$id]) {
            array_unshift($path, $id);
        }
        return $path;
    }
}
