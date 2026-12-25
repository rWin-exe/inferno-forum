<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Api;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Admin\MemberChange;
use Inferno\Admin\MemberEditor;
use Inferno\Admin\MemberSearch;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Api\ApiPresenter;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\Node;
use Inferno\Forum\NodeEditor;
use Inferno\Forum\NodeRepository;
use Inferno\Group\GroupDirectory;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\HttpException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireApiAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Language;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Privacy\AccountEraser;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\Route;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\System\Check;
use Inferno\System\SystemCheck;
use Inferno\User\JoinNotifier;
use Inferno\User\SystemGroup;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserService;
use Inferno\User\UserState;
use Inferno\Validation\Field;
use Inferno\Validation\Validator;

/**
 * Administration over the REST API (see docs/API.md): accounts, their groups,
 * and forums. It takes the "admin" scope, which only full administrators
 * give, and the member's own rights as an administrator.
 *
 * A key has no second factor and asks nobody to confirm. So it cannot do
 * what would hand the board to whoever finds it: accounts and groups of the
 * team, passwords, e-mail addresses, permissions, settings, keys and
 * webhooks are changed in the Admin control panel only.
 */
#[RouteGroup(prefix: '/api/v1/admin', name: 'api.v1.admin', middleware: [RequireApiAdmin::class])]
final class AdminApiController extends Controller
{
    /** Names of forum settings that differ from those of the form. */
    private const array NODE_FIELDS = ['type' => 'node_type', 'mode' => 'forum_mode'];

    public function __construct(
        private readonly Connection $db,
        private readonly MemberSearch $search,
        private readonly MemberEditor $members,
        private readonly UserRepository $users,
        private readonly UserService $accounts,
        private readonly JoinNotifier $joins,
        private readonly AccountEraser $eraser,
        private readonly PrivilegeGuard $guard,
        private readonly GroupDirectory $groups,
        private readonly NodeRepository $nodes,
        private readonly NodeEditor $nodeEditor,
        private readonly SystemCheck $system,
        private readonly AdminLog $log,
        private readonly Clock $clock,
    ) {
    }

    #[Get('/members', name: '.members')]
    public function listMembers(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $input = Validator::validate($request->query, [
            'q' => Field::text()->max(100),
            'email' => Field::text()->max(255),
            'state' => Field::choice(MemberSearch::states()),
            'group_id' => Field::int()->min(0)->default(0),
        ]);
        [$page, $perPage] = ApiPresenter::paging($request, 40);
        $found = $this->search->find($input->string('q'), $input->string('state'), $page, $perPage, $input->string('email'), $input->int('group_id'));
        $secondary = $this->search->secondaryGroups(array_map(static fn (array $row): int => (int) $row['id'], $found['members']));
        return $this->json([
            'data' => array_map(static fn (array $row): array => ApiPresenter::account($row, $secondary[(int) $row['id']] ?? []), $found['members']),
            'meta' => ApiPresenter::meta($page, $perPage, $found['total']),
        ]);
    }

    #[Get('/members/{id:int}', name: '.member')]
    public function member(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        return $this->json(['data' => $this->showMember($this->users->find($id) ?? $this->notFound())]);
    }

    /**
     * Creates an account that can be used at once. Without a password the
     * member sets one through "forgot password", or signs in with a provider.
     */
    #[Post('/members', name: '.member.create', csrf: false)]
    public function createMember(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $input = $this->validate($request, [
            'username' => Field::text()->required()->max(50),
            'email' => Field::email()->required(),
            'password' => Field::secret()->max(4096),
            'primary_group_id' => Field::int()->min(1)->default(SystemGroup::Registered->value),
            'group_ids' => Field::intList(),
            'email_confirmed' => Field::bool(),
        ]);
        $primary = $input->int('primary_group_id');
        $secondary = array_values(array_diff($input->ints('group_ids'), [$primary]));
        $this->assertOrdinaryGroups(['primary_group_id' => [$primary], 'group_ids' => $secondary]);
        $member = $this->accounts->create(
            $input->string('username'),
            $input->string('email'),
            $input->string('password') !== '' ? $input->string('password') : null,
            $primary,
            UserState::Valid,
            $secondary,
        );
        if ($input->bool('email_confirmed')) {
            $this->users->update($member->id, ['email_confirmed_at' => $this->clock->timestamp()]);
        }
        $this->joins->joined($member);
        $this->log->record($visitor, 'member_create', 'user', $member->id, label: $member->username);
        return $this->json(['data' => $this->showMember($this->users->find($member->id) ?? $member)], 201);
    }

    #[Route('/members/{id:int}', methods: ['PATCH'], name: '.member.update', csrf: false)]
    public function updateMember(Request $request, Visitor $visitor, int $id): Response
    {
        $member = $this->ordinaryMember($visitor, $id);
        $sent = static fn (string $name): bool => array_key_exists($name, $request->body);
        foreach (['email', 'password'] as $name) {
            if ($sent($name)) {
                throw new ValidationException([$name => $this->t('api.not_over_the_api')]);
            }
        }
        $input = $this->validate($request, [
            'username' => Field::text()->max(50)->required($sent('username')),
            'state' => Field::choice([UserState::Valid->value, UserState::Disabled->value])->required($sent('state')),
            'custom_title' => Field::text()->max(100),
            'primary_group_id' => Field::int()->min(1)->required($sent('primary_group_id')),
            'group_ids' => Field::intList(),
        ]);
        if (!array_any(['username', 'state', 'custom_title', 'primary_group_id', 'group_ids'], $sent)) {
            throw new ValidationException(['member' => $this->t('api.nothing_to_change')]);
        }
        $this->assertOrdinaryGroups([
            'primary_group_id' => $sent('primary_group_id') ? [$input->int('primary_group_id')] : [],
            'group_ids' => $input->ints('group_ids'),
        ]);
        $this->members->update($visitor, $member, new MemberChange(
            username: $sent('username') ? $input->string('username') : null,
            state: $sent('state') ? UserState::from($input->string('state')) : null,
            primaryGroup: $sent('primary_group_id') ? $input->int('primary_group_id') : null,
            secondaryGroups: $sent('group_ids') ? $input->ints('group_ids') : null,
            customTitle: $sent('custom_title') ? $input->string('custom_title') : null,
        ));
        return $this->json(['data' => $this->showMember($this->users->find($member->id) ?? $member)]);
    }

    /** Deletes an account at once; "confirm_username" has to name it. Its content stays or goes as the privacy setting says. */
    #[Route('/members/{id:int}', methods: ['DELETE'], name: '.member.delete', csrf: false)]
    public function deleteMember(Request $request, Visitor $visitor, int $id): Response
    {
        $member = $this->ordinaryMember($visitor, $id);
        $refusal = $this->eraser->refusal($member);
        if ($refusal !== null) {
            throw new ForbiddenException($refusal);
        }
        if ($request->string('confirm_username') !== $member->username) {
            throw new ValidationException(['confirm_username' => $this->t('api.confirm_username')]);
        }
        $this->eraser->erase($member);
        $this->log->record($visitor, 'member_delete', 'user', $member->id);
        return ApiPresenter::nothing();
    }

    /** Adds the member to a group; the others they have stay. Being in it already changes nothing. */
    #[Route('/members/{id:int}/groups/{group:int}', methods: ['PUT'], name: '.member.group.add', csrf: false)]
    public function addToGroup(Visitor $visitor, int $id, int $group): Response
    {
        return $this->changeGroup($visitor, $id, $group, true);
    }

    /** Takes the member out of a group, unless it is their main one. */
    #[Route('/members/{id:int}/groups/{group:int}', methods: ['DELETE'], name: '.member.group.remove', csrf: false)]
    public function removeFromGroup(Visitor $visitor, int $id, int $group): Response
    {
        return $this->changeGroup($visitor, $id, $group, false);
    }

    #[Get('/groups', name: '.groups')]
    public function listGroups(Visitor $visitor): Response
    {
        if (!$visitor->can(Permission::AdminGroups)) {
            $visitor->authorize(Permission::AdminMembers);
        }
        $rows = $this->db->select('SELECT id, title, description, user_title FROM user_groups WHERE id <> ? ORDER BY display_priority DESC, id', [SystemGroup::Guest->value]);
        $counts = $this->groups->memberCounts(array_map(static fn (array $row): int => (int) $row['id'], $rows));
        $privileged = $this->guard->privilegedGroupIds();
        return $this->json(['data' => array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'description' => (string) $row['description'],
            'user_title' => (string) $row['user_title'],
            'member_count' => $counts[(int) $row['id']] ?? 0,
            'is_team' => in_array((int) $row['id'], $privileged, true),
        ], $rows)]);
    }

    /** A category, forum or link with all of its settings. */
    #[Get('/forums/{id:int}', name: '.forum')]
    public function forum(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        return $this->json(['data' => $this->showForum($this->nodes->find($id) ?? $this->notFound())]);
    }

    #[Post('/forums', name: '.forum.create', csrf: false)]
    public function createForum(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        // What the form on the website has ticked for a new forum.
        $id = $this->saveForum(fn (array $values): int => $this->nodeEditor->create($visitor, $values), $request->body, ['node_type' => 'forum', 'allow_posting' => true, 'count_messages' => true]);
        return $this->json(['data' => $this->showForum($this->nodes->find($id) ?? $this->notFound())], 201);
    }

    #[Route('/forums/{id:int}', methods: ['PATCH'], name: '.forum.update', csrf: false)]
    public function updateForum(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $node = $this->nodes->find($id) ?? $this->notFound();
        $current = $this->nodeEditor->current($node);
        if (array_intersect(array_keys(self::formNames($request->body)), array_keys($current)) === []) {
            throw new ValidationException(['forum' => $this->t('api.nothing_to_change')]);
        }
        $this->saveForum(function (array $values) use ($visitor, $node): int {
            $this->nodeEditor->update($visitor, $node, $values);
            return $node->id;
        }, $request->body, $current);
        return $this->json(['data' => $this->showForum($node)]);
    }

    /** Deletes an empty category, forum or link. */
    #[Route('/forums/{id:int}', methods: ['DELETE'], name: '.forum.delete', csrf: false)]
    public function deleteForum(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $this->nodeEditor->delete($visitor, $this->nodes->find($id) ?? $this->notFound());
        return ApiPresenter::nothing();
    }

    /** The system status, for monitoring: what the Admin control panel shows, without its slow checks. */
    #[Get('/status', name: '.status')]
    public function status(Request $request, Visitor $visitor): Response
    {
        if (!$visitor->isFullAdministrator()) {
            throw new ForbiddenException($this->t('admin.full_admin_only'));
        }
        $groups = $this->system->run($request, quick: true);
        $summary = SystemCheck::summary($groups);
        return $this->json(['data' => [
            'state' => $summary['problem'] > 0 ? 'problem' : ($summary['warning'] > 0 ? 'warning' : 'ok'),
            'problems' => $summary['problem'],
            'warnings' => $summary['warning'],
            'checks' => array_merge(...array_map(
                static fn (string $title, array $checks): array => array_map(
                    static fn (Check $c): array => ['group' => $title, 'name' => $c->label, 'state' => $c->state->value, 'detail' => $c->detail, 'hint' => $c->hint],
                    $checks,
                ),
                array_keys($groups),
                array_values($groups),
            )),
        ]]);
    }

    /**
     * An account the API may change: nobody of the team.
     */
    private function ordinaryMember(Visitor $visitor, int $id): User
    {
        $visitor->authorize(Permission::AdminMembers);
        $member = $this->users->find($id) ?? $this->notFound();
        if ($member->isStaff || $this->guard->isPrivileged($member)) {
            throw self::staffProtected();
        }
        return $member;
    }

    private static function staffProtected(): HttpException
    {
        return new HttpException(403, '', phrase: 'api.staff_protected', fixedCode: 'staff_protected');
    }

    /**
     * @param array<string, list<int>> $groups by the name they were sent as
     */
    private function assertOrdinaryGroups(array $groups): void
    {
        $all = $this->db->ints('SELECT id FROM user_groups WHERE id <> ?', [SystemGroup::Guest->value]);
        foreach ($groups as $name => $ids) {
            if (array_diff($ids, $all) !== []) {
                throw new ValidationException([$name => $this->t('api.group_unknown')]);
            }
            if (array_intersect($ids, $this->guard->privilegedGroupIds()) !== []) {
                throw self::staffProtected();
            }
        }
    }

    private function changeGroup(Visitor $visitor, int $id, int $group, bool $add): Response
    {
        $member = $this->ordinaryMember($visitor, $id);
        $title = $this->db->scalar('SELECT title FROM user_groups WHERE id = ? AND id <> ?', [$group, SystemGroup::Guest->value]) ?? $this->notFound();
        $this->assertOrdinaryGroups(['group' => [$group]]);
        if (!$add && $member->primaryGroupId === $group) {
            throw new ValidationException(['group' => $this->t('api.main_group')]);
        }
        if ($add ? $this->users->addToGroup($member->id, $group) : $this->users->removeFromGroup($member->id, $group)) {
            $this->log->record($visitor, 'member_update', 'user', $member->id, changes: [Changes::one('secondary_groups', $add ? [] : [(string) $title], $add ? [(string) $title] : [])], label: $member->username);
        }
        return $this->json(['data' => $this->showMember($this->users->find($member->id) ?? $member)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function showMember(User $member): array
    {
        $row = $this->db->first(
            'SELECT id, username, email, email_confirmed_at, email_unreachable_at, state, is_banned, is_staff, created_at, last_activity_at, message_count, avatar_version, custom_title, primary_group_id FROM users WHERE id = ?',
            [$member->id],
        ) ?? $this->notFound();
        return ApiPresenter::account($row, $this->search->secondaryGroups([$member->id])[$member->id] ?? []);
    }

    /**
     * @param \Closure(array<array-key, mixed>): int $save with everything the form would send
     * @param array<array-key, mixed> $body what the request names
     * @param array<string, scalar|null> $otherwise what stands where the request names nothing
     */
    private function saveForum(\Closure $save, array $body, array $otherwise): int
    {
        try {
            return $save(self::formNames($body) + $otherwise);
        } catch (ValidationException $e) {
            $names = array_flip(self::NODE_FIELDS);
            throw new ValidationException(array_combine(array_map(static fn (string $field): string => $names[$field] ?? $field, array_keys($e->errors)), $e->errors));
        }
    }

    /**
     * The settings a request names, as the form names them.
     *
     * @param array<array-key, mixed> $body
     * @return array<array-key, mixed>
     */
    private static function formNames(array $body): array
    {
        $values = [];
        foreach ($body as $name => $value) {
            $values[self::NODE_FIELDS[$name] ?? $name] = $value;
        }
        if (is_string($values['language'] ?? null)) {
            // As the API shows it ("pt-BR"), not as the board stores it.
            $values['language'] = str_replace('-', '_', $values['language']);
        }
        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function showForum(Node $node): array
    {
        $values = $this->nodeEditor->current($node);
        $shown = ['id' => $node->id];
        $names = array_flip(self::NODE_FIELDS);
        foreach ($values as $name => $value) {
            $shown[$names[$name] ?? $name] = match ($name) {
                'parent_id', 'display_order', 'vote_limit' => (int) $value,
                'allow_posting', 'moderate_threads', 'moderate_replies', 'count_messages', 'require_prefix', 'rules_ack' => (bool) $value,
                'language' => (string) $value === '' ? null : Language::tag((string) $value),
                default => (string) $value,
            };
        }
        return $shown;
    }
}
