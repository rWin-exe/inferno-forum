<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\NodeRepository;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionExplainer;
use Inferno\Permission\PermissionTrace;
use Inferno\Permission\Scope;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Support\Value;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;

/**
 * Why a member, a group or guests may or may not do something: one
 * permission traced through every group and level, or all permissions of a
 * forum at once with a link to each trace.
 */
#[RouteGroup(prefix: '/admin/permissions', name: 'admin.permissions', middleware: [RequireAdmin::class])]
final class PermissionExplainController extends Controller
{
    public function __construct(
        private readonly PermissionExplainer $explainer,
        private readonly UserRepository $users,
        private readonly NodeRepository $nodes,
        private readonly Connection $db,
    ) {
    }

    #[Get('/explain', name: '.explain')]
    public function explain(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $groups = [];
        foreach ($this->db->select('SELECT id, title FROM user_groups ORDER BY display_priority DESC, id') as $row) {
            $groups[Value::int($row['id'])] = Value::string($row['title']);
        }
        $tree = $this->nodes->tree();
        $forums = $tree->flatten();
        $nodeId = $request->int('node');
        $node = $nodeId > 0 ? $tree->get($nodeId) : null;
        $permission = Permission::tryFrom($request->string('permission'));

        // Who: a member by name, a group, or guests.
        $who = in_array($request->string('who'), ['member', 'group'], true) ? $request->string('who') : 'guest';
        $member = null;
        $groupIds = [SystemGroup::Guest->value];
        $selectedGroup = 0;
        $error = null;
        if ($who === 'member') {
            $name = trim($request->string('member'));
            $member = $name === '' ? null : $this->users->findByUsername($name);
            if ($member === null) {
                $error = $name === '' ? null : $this->t('admin.explain_no_member', ['name' => $name]);
            } else {
                $groupIds = $this->explainer->groupsOf($member);
            }
        } elseif ($who === 'group') {
            $selectedGroup = isset($groups[$request->int('group')]) ? $request->int('group') : SystemGroup::Registered->value;
            $groupIds = [$selectedGroup];
        }
        $ready = $who !== 'member' || $member !== null;

        $trace = $ready && $permission !== null ? $this->explainer->forGroups($groupIds, $permission, $permission->scope() === Scope::Node ? ($node->id ?? 0) : 0) : null;
        // Without one permission: all of them where asked, each with its answer.
        $overview = [];
        if ($ready && $permission === null && ($request->input('who') !== null || $request->input('node') !== null)) {
            foreach (Permission::cases() as $each) {
                if ($node !== null && $each->scope() !== Scope::Node) {
                    continue;
                }
                $overview[$each->category()][] = [$each, $this->explainer->forGroups($groupIds, $each, $each->scope() === Scope::Node ? ($node->id ?? 0) : 0)->allowed];
            }
        }
        return $this->render('admin/permissions-explain', [
            'section' => 'groups',
            'groups' => $groups,
            'forums' => $forums,
            'nodeTitles' => array_column(array_map(static fn (array $entry): array => [$entry['node']->id, $entry['node']->title], $forums), 1, 0),
            'categories' => NodeController::categorize(Permission::cases()),
            'who' => $who,
            'memberName' => $member->username ?? trim($request->string('member')),
            'member' => $member,
            'groupId' => $selectedGroup,
            'groupIds' => $groupIds,
            'node' => $node,
            'permission' => $permission,
            'trace' => $trace,
            'verdict' => $trace === null ? null : self::verdict($trace, $groups, array_column(array_map(static fn (array $entry): array => [$entry['node']->id, $entry['node']->title], $forums), 1, 0)),
            'conditions' => $member !== null && $permission !== null ? $this->explainer->conditions($member, $permission) : [],
            'overview' => $overview,
            'query' => ['who' => $who, 'member' => $who === 'member' ? ($member->username ?? null) : null, 'group' => $who === 'group' ? $selectedGroup : null, 'node' => $node->id ?? null],
            'error' => $error,
        ]);
    }

    /**
     * How the trace reads in one sentence: the phrase key and its arguments.
     *
     * @param array<int, string> $groups
     * @param array<int, string> $nodeTitles
     * @return array{0: string, 1: array<string, scalar>}
     */
    private static function verdict(PermissionTrace $trace, array $groups, array $nodeTitles): array
    {
        return match (true) {
            $trace->hiddenBy > 0 => ['admin.explain_hidden', ['forum' => $nodeTitles[$trace->hiddenBy] ?? (string) $trace->hiddenBy]],
            $trace->neverWins() => ['admin.explain_never', ['groups' => self::names($trace->neverFrom(), $groups)]],
            $trace->allowed => ['admin.explain_allowed', ['groups' => self::names($trace->allowedBy(), $groups)]],
            default => ['admin.explain_not_set', []],
        };
    }

    /**
     * @param array<int> $ids
     * @param array<int, string> $groups
     */
    private static function names(array $ids, array $groups): string
    {
        $names = [];
        foreach ($ids as $id) {
            $names[] = $groups[$id] ?? (string) $id;
        }
        return implode(', ', $names);
    }
}
