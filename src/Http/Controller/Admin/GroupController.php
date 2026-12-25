<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Group\Group;
use Inferno\Group\GroupAccess;
use Inferno\Group\GroupDirectory;
use Inferno\Group\GroupMembership;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Permission\Scope;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Support\Value;
use Inferno\User\GroupMention;
use Inferno\User\GroupMentions;
use Inferno\User\GroupStyle;
use Inferno\User\SystemGroup;
use Inferno\User\TitleLadder;
use Inferno\User\UserRepository;
use Inferno\User\UserState;
use Inferno\Validation\Field;

#[RouteGroup(prefix: '/admin/groups', name: 'admin.groups', middleware: [RequireAdmin::class])]
final class GroupController extends Controller
{
    public function __construct(
        private readonly Connection $db,
        private readonly PermissionService $permissions,
        private readonly AdminLog $log,
        private readonly Clock $clock,
        private readonly PrivilegeGuard $guard,
        private readonly TitleLadder $ladder,
        private readonly GroupMentions $groupMentions,
        private readonly GroupDirectory $directory,
        private readonly GroupMembership $membership,
        private readonly UserRepository $users,
        private readonly ContentTranslations $translations,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $groups = $this->db->select(
            'SELECT g.*, (SELECT COUNT(*) FROM users u WHERE u.primary_group_id = g.id) AS primary_count,
                    (SELECT COUNT(*) FROM user_group_members m WHERE m.group_id = g.id) AS secondary_count
             FROM user_groups g ORDER BY g.display_priority DESC, g.id',
        );
        return $this->render('admin/groups/index', ['section' => 'groups', 'groups' => $groups, 'ladder' => $this->ladder->steps(), 'maxSteps' => TitleLadder::MAX_STEPS]);
    }

    /**
     * Saves the whole title ladder at once; rows left empty are dropped.
     * Nothing is saved when a row is incomplete or two rows share a count.
     */
    #[Post('/title-ladder', name: '.ladder')]
    public function saveLadder(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $rows = $request->input('ladder');
        $steps = [];
        $valid = true;
        foreach (is_array($rows) ? $rows : [] as $row) {
            $min = is_array($row) && is_string($row['min'] ?? null) ? trim($row['min']) : '';
            $title = is_array($row) && is_string($row['title'] ?? null) ? trim($row['title']) : '';
            if ($min === '' && $title === '') {
                continue;
            }
            if ($title === '' || mb_strlen($title) > TitleLadder::TITLE_MAX || preg_match('/^\d{1,8}$/', $min) !== 1
                || (int) $min > TitleLadder::MAX_MESSAGES || isset($steps[(int) $min])) {
                $valid = false;
                break;
            }
            $steps[(int) $min] = $title;
        }
        if (!$valid || count($steps) > TitleLadder::MAX_STEPS) {
            $this->flash($this->t($valid ? 'admin.title_ladder_too_many' : 'admin.title_ladder_invalid', ['max' => TitleLadder::MAX_STEPS]), 'error');
            return $this->redirect($this->url('admin.groups') . '#title-ladder');
        }
        ksort($steps);
        $after = array_map(static fn (int $min, string $title): array => ['min_messages' => $min, 'title' => $title], array_keys($steps), array_values($steps));
        $before = $this->ladder->steps();
        if ($before !== $after) {
            $this->ladder->replace($after);
            $this->log->record($visitor, 'title_ladder_update', changes: [Changes::one('title_ladder', TitleLadder::describe($before), TitleLadder::describe($after))]);
        }
        $this->flash($this->t('common.saved'));
        return $this->redirect($this->url('admin.groups') . '#title-ladder');
    }

    #[Get('/create', name: '.create')]
    public function createForm(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        return $this->form(null);
    }

    #[Post('/create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $input = $this->input($request);
        $this->guard->assertCanEditGroup($visitor, null, $input['is_staff']);
        $id = $this->db->insert('user_groups', [...$input, 'is_system' => false, 'created_at' => $this->clock->timestamp()]);
        $this->directory->forget();
        // Members' titles are translated by what they say.
        $this->translations->refresh();
        $this->log->record($visitor, 'group_create', 'group', $id, label: $input['title']);
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('admin.groups.permissions', ['id' => $id]);
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        return $this->form($this->find($id));
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $this->find($id);
        $input = $this->input($request, $id);
        // Staff groups, and making a group one, are for full administrators.
        $this->guard->assertCanEditGroup($visitor, $id, $input['is_staff']);
        $before = $this->snapshot($id);
        $this->db->update('user_groups', $input, ['id' => $id]);
        if ($input['access'] === GroupAccess::Internal->value && $before['access'] !== $input['access']) {
            // Nobody asks or is invited any more, so nothing is left to answer.
            $this->membership->close($id);
        }
        $this->directory->forget();
        // Members' titles are translated by what they say.
        $this->translations->refresh();
        // Staff flag is denormalised onto members of the group.
        $this->db->execute(
            'UPDATE users SET is_staff = CASE WHEN EXISTS (SELECT 1 FROM user_groups g WHERE g.is_staff = 1 AND (g.id = users.primary_group_id
                OR g.id IN (SELECT m.group_id FROM user_group_members m WHERE m.user_id = users.id))) THEN 1 ELSE 0 END',
        );
        $this->log->record($visitor, 'group_update', 'group', $id, changes: Changes::between($before, $this->snapshot($id)), label: $input['title']);
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('admin.groups');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $group = $this->find($id);
        $this->guard->assertCanEditGroup($visitor, $id, false);
        if ((bool) $group['is_system'] || (int) $this->db->scalar('SELECT COUNT(*) FROM users WHERE primary_group_id = ?', [$id]) > 0) {
            $this->flash($this->t('admin.group_in_use'), 'error');
            return $this->redirectTo('admin.groups');
        }
        $remaining = array_values(array_diff($visitor->user->groupIds ?? [], [$id]));
        if (!$this->guard->keepsOwnAccess($visitor, Permission::AdminGroups, $remaining)) {
            $this->flash($this->t('admin.would_lock_you_out'), 'error');
            return $this->redirectTo('admin.groups');
        }
        $this->db->transaction(function (Connection $db) use ($id): void {
            $db->delete('user_group_members', ['group_id' => $id]);
            $db->delete('permission_entries', ['group_id' => $id]);
            $this->membership->forget($id);
            $db->delete('user_groups', ['id' => $id]);
            $this->translations->forget(Translatable::Group, [$id]);
            // Members' combinations no longer include the group.
            $db->execute('UPDATE users SET permission_combination_id = 0');
        });
        $this->permissions->rebuildAll();
        $this->directory->forget();
        $this->log->record($visitor, 'group_delete', 'group', $id, label: (string) $group['title']);
        $this->flash($this->t('common.saved'));
        return $this->redirectTo('admin.groups');
    }

    /** Makes a member a leader of the group, who then decides about requests and invites members. */
    #[Post('/{id:int}/leaders', name: '.leaders')]
    public function addLeader(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $group = $this->led($visitor, $id);
        $name = ltrim(trim($request->string('leader')), '@');
        $member = $name === '' ? null : $this->users->findByUsername($name);
        if ($member === null || $member->state !== UserState::Valid || $member->isBanned) {
            throw new ValidationException(['leader' => $this->t('groups.invite_error_member')], ['leader' => $name]);
        }
        if ($this->membership->addLeader($group, $member)) {
            $this->log->record($visitor, 'group_leader_add', 'user', $member->id, ['group' => $group->title, 'group_id' => $group->id], label: $member->username);
        }
        $this->flash($this->t('admin.group_leader_added', ['name' => $member->username]));
        return $this->redirect($this->url('admin.groups.edit', ['id' => $group->id]) . '#leaders');
    }

    #[Post('/{id:int}/leaders/{userId:int}/remove', name: '.leaders.remove')]
    public function removeLeader(Visitor $visitor, int $id, int $userId): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $group = Group::fromRow($this->find($id));
        $this->guard->assertCanEditGroup($visitor, $group->id, false);
        $name = $this->users->find($userId)->username ?? '';
        if ($this->membership->removeLeader($group, $userId)) {
            $this->log->record($visitor, 'group_leader_remove', 'user', $userId, ['group' => $group->title, 'group_id' => $group->id], label: $name);
        }
        $this->flash($this->t('admin.group_leader_removed', ['name' => $name]));
        return $this->redirect($this->url('admin.groups.edit', ['id' => $group->id]) . '#leaders');
    }

    #[Get('/{id:int}/permissions', name: '.permissions')]
    public function permissionsForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $group = $this->find($id);
        return $this->render('admin/permissions', [
            'section' => 'groups',
            'title' => $this->t('admin.group_permissions_for', ['group' => $group['title']]),
            'scope' => Scope::Global,
            'groups' => [],
            'groupId' => $id,
            'values' => $this->permissions->entries($id),
            'action' => $this->url('admin.groups.permissions', ['id' => $id]),
            'switchUrl' => '',
            'explainUrl' => $this->url('admin.permissions.explain', [], ['who' => 'group', 'group' => $id, 'node' => 0]),
            'categories' => NodeController::categorize(Permission::cases()),
        ]);
    }

    #[Post('/{id:int}/permissions')]
    public function savePermissions(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $group = $this->find($id);
        $chosen = Value::array($request->body['perm'] ?? null);
        $values = [];
        foreach (Permission::cases() as $permission) {
            $value = PermissionValue::tryFrom(Value::int($chosen[$permission->value] ?? null));
            // At the global level "Deny" means the same as "not set".
            $values[$permission->value] = $value === PermissionValue::Deny ? null : $value;
        }
        $this->guard->assertCanSetGroupPermissions($visitor, $id, $values, $this->permissions->entries($id));
        if ($id === SystemGroup::Administrator->value && ($values[Permission::AdminAccess->value] ?? null) !== PermissionValue::Allow) {
            // Never lock every administrator out of the Admin CP.
            $values[Permission::AdminAccess->value] = PermissionValue::Allow;
            $values[Permission::AdminGroups->value] = PermissionValue::Allow;
        }
        // "Never" on a group the administrator is in would take their own rights away too.
        if (!$this->guard->keepsOwnAccess($visitor, Permission::AdminGroups, groupId: $id, replacement: $values)) {
            $this->flash($this->t('admin.would_lock_you_out'), 'error');
            return $this->redirectTo('admin.groups.permissions', ['id' => $id]);
        }
        $before = $this->permissions->entries($id);
        $this->permissions->saveEntries($id, 0, $values);
        $this->log->record($visitor, 'group_permissions', 'group', $id, changes: Changes::permissions($before, $values, inForum: false), label: (string) $group['title']);
        $this->flash($this->t('admin.permissions_saved'));
        return $this->redirectTo('admin.groups.permissions', ['id' => $id]);
    }

    /**
     * @return array<string, scalar|null>
     */
    private function find(int $id): array
    {
        return $this->db->first('SELECT * FROM user_groups WHERE id = ?', [$id]) ?? $this->notFound();
    }

    /**
     * @param array<string, scalar|null>|null $group user_groups columns, null for a new group
     */
    private function form(?array $group): Response
    {
        $id = (int) ($group['id'] ?? 0);
        return $this->render('admin/groups/form', [
            'section' => 'groups',
            'group' => $group,
            'styles' => GroupStyle::cases(),
            'accesses' => GroupAccess::cases(),
            // Why the group is only for administrators: one of the board's own, or one with staff rights.
            'closedBecause' => match (true) {
                $id === 0, isset($this->guard->ordinaryGroups()[$id]) => null,
                SystemGroup::tryFrom($id) !== null => 'system',
                default => 'staff',
            },
            'leaders' => $id > 0 ? $this->directory->leaders([$id])[$id] ?? [] : [],
            'mentionMax' => GroupMentions::MAX_RECIPIENTS,
            'mentionPerHour' => GroupMentions::PER_HOUR,
        ]);
    }

    /** A group that can have leaders: ordinary, and not only for administrators. */
    private function led(Visitor $visitor, int $id): Group
    {
        $group = Group::fromRow($this->find($id));
        $this->guard->assertCanEditGroup($visitor, $group->id, false);
        if ($group->access === GroupAccess::Internal || !isset($this->guard->ordinaryGroups()[$group->id])) {
            throw new ValidationException(['leader' => $this->t('admin.group_leaders_not_here')]);
        }
        return $group;
    }

    /**
     * The group's columns for the administration log, without the
     * normalised copies of its name for mentions.
     *
     * @return array<string, mixed>
     */
    private function snapshot(int $id): array
    {
        return array_diff_key($this->log->snapshot('user_groups', $id), ['mention_key' => true, 'mention_skeleton' => true]);
    }

    /**
     * The group's columns from the form.
     *
     * @return array{title: string, user_title: string, style: string, display_priority: int, is_staff: bool, ladder_titles: bool, mentionable_by: string, upload_quota_mb: int, access: string, description?: string|null, description_html?: string|null, render_version?: int, mention_name: string, mention_key: string, mention_skeleton: string}
     * @throws ValidationException
     */
    private function input(Request $request, int $groupId = 0): array
    {
        $input = $this->validate($request, [
            'title' => Field::text()->required()->max(100),
            'user_title' => Field::text()->max(100),
            'style' => Field::choice(GroupStyle::values())->default(''),
            'display_priority' => Field::int()->min(0)->max(100000)->default(0),
            'is_staff' => Field::bool(),
            'ladder_titles' => Field::bool(),
            'mention_name' => Field::text()->max(50),
            'mentionable_by' => Field::choice([GroupMention::BY_STAFF, GroupMention::BY_MEMBERS])->default(GroupMention::BY_STAFF),
            // Megabytes; 0 for no limit.
            'upload_quota_mb' => Field::int()->min(0)->max(1_000_000)->default(0),
            'access' => Field::choice(GroupAccess::values())->default(GroupAccess::Internal->value),
            'description' => Field::textarea()->max(5000),
        ]);
        $name = $input->string('mention_name');
        $error = $this->groupMentions->nameError($name, $groupId);
        if ($error !== null) {
            throw new ValidationException(['mention_name' => $this->t($error)], $input->all());
        }
        // Nobody gets staff rights by joining: such a group is for administrators alone.
        $access = $input->string('access');
        if ($access !== GroupAccess::Internal->value && ($input->bool('is_staff') || ($groupId > 0 && !isset($this->guard->ordinaryGroups()[$groupId])))) {
            throw new ValidationException(['access' => $this->t('admin.group_access_staff')], $input->all());
        }
        return [
            'title' => $input->string('title'),
            'user_title' => $input->string('user_title'),
            'style' => $input->string('style'),
            'display_priority' => $input->int('display_priority'),
            'is_staff' => $input->bool('is_staff'),
            'ladder_titles' => $input->bool('ladder_titles'),
            'mentionable_by' => $input->string('mentionable_by'),
            'upload_quota_mb' => $input->int('upload_quota_mb'),
            'access' => $access,
            // The form leaves the description out for groups that have no page.
            ...(array_key_exists('description', $request->body) ? $this->directory->describe($input->string('description')) : []),
            ...$this->groupMentions->columns($name),
        ];
    }
}
