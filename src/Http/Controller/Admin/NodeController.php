<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Admin\PrivilegeGuard;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\LanguageSections;
use Inferno\Forum\Node;
use Inferno\Forum\NodeEditor;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ConflictException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Permission\Scope;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Support\Value;

#[RouteGroup(prefix: '/admin/nodes', name: 'admin.nodes', middleware: [RequireAdmin::class])]
final class NodeController extends Controller
{
    public function __construct(
        private readonly NodeRepository $nodes,
        private readonly PermissionService $permissions,
        private readonly AdminLog $log,
        private readonly Connection $db,
        private readonly PrivilegeGuard $guard,
        private readonly LanguageSections $languages,
        private readonly NodeEditor $editor,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        return $this->render('admin/nodes/index', [
            'section' => 'nodes',
            'entries' => $this->nodes->tree()->flatten(),
            'languageNames' => $this->languages->choices(),
        ]);
    }

    #[Get('/create', name: '.create')]
    public function createForm(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        return $this->form(null, NodeType::tryFrom($request->string('type')) ?? NodeType::Forum, $request->int('parent'));
    }

    #[Post('/create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $this->editor->create($visitor, $request->body);
        $this->flash($this->t('admin.node_saved'));
        return $this->redirectTo('admin.nodes');
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $node = $this->nodes->find($id) ?? $this->notFound();
        return $this->form($node, $node->type, $node->parentId);
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $node = $this->nodes->find($id) ?? $this->notFound();
        $this->editor->update($visitor, $node, $request->body);
        $this->flash($this->t('admin.node_saved'));
        return $this->redirectTo('admin.nodes');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $node = $this->nodes->find($id) ?? $this->notFound();
        try {
            $this->editor->delete($visitor, $node);
        } catch (ConflictException $e) {
            $this->flash($e->getMessage(), 'error');
            return $this->redirectTo('admin.nodes');
        }
        $this->flash($this->t('admin.node_deleted'));
        return $this->redirectTo('admin.nodes');
    }

    #[Post('/{id:int}/move', name: '.move')]
    public function move(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $node = $this->nodes->find($id) ?? $this->notFound();
        $siblings = $this->nodes->tree()->children($node->parentId);
        $index = (int) array_find_key($siblings, static fn (Node $n): bool => $n->id === $node->id);
        $target = $index + ($request->string('direction') === 'up' ? -1 : 1);
        if (isset($siblings[$target])) {
            [$siblings[$index], $siblings[$target]] = [$siblings[$target], $siblings[$index]];
            $this->db->transaction(function (Connection $db) use ($siblings): void {
                foreach ($siblings as $position => $sibling) {
                    $db->update('nodes', ['display_order' => ($position + 1) * 10], ['id' => $sibling->id]);
                }
            });
            $this->editor->afterChange();
            $this->log->record($visitor, 'node_move', 'node', $node->id, label: $node->title);
        }
        return $this->redirectTo('admin.nodes');
    }

    #[Get('/{id:int}/permissions', name: '.permissions')]
    public function permissionsForm(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $node = $this->nodes->find($id) ?? $this->notFound();
        $groups = $this->db->pairs('SELECT id, title FROM user_groups ORDER BY display_priority DESC, id');
        $groupId = array_key_exists($request->int('group'), $groups) ? $request->int('group') : (int) array_key_first($groups);
        return $this->render('admin/permissions', [
            'section' => 'nodes',
            'title' => $this->t('admin.node_permissions_for', ['node' => $node->title]),
            'scope' => Scope::Node,
            'groups' => $groups,
            'groupId' => $groupId,
            'values' => $this->permissions->entries($groupId, $node->id),
            // Shown next to each permission, so "Inherit" says what it would give.
            'inherited' => $this->permissions->inheritedEntries($groupId, array_map(static fn (Node $n): int => $n->id, $this->nodes->tree()->ancestors($node->id))),
            'action' => $this->url('admin.nodes.permissions', ['id' => $node->id], ['group' => $groupId]),
            'switchUrl' => $this->url('admin.nodes.permissions', ['id' => $node->id]),
            'explainUrl' => $this->url('admin.permissions.explain', [], ['who' => 'group', 'group' => $groupId, 'node' => $node->id]),
            'categories' => self::categorize(Permission::inScope(Scope::Node)),
        ]);
    }

    #[Post('/{id:int}/permissions')]
    public function savePermissions(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $node = $this->nodes->find($id) ?? $this->notFound();
        $groupId = $request->int('group');
        if ($this->db->scalar('SELECT 1 FROM user_groups WHERE id = ?', [$groupId]) === null) {
            $this->notFound();
        }
        $chosen = Value::array($request->body['perm'] ?? null);
        $values = [];
        foreach (Permission::inScope(Scope::Node) as $permission) {
            $values[$permission->value] = PermissionValue::tryFrom(Value::int($chosen[$permission->value] ?? null));
        }
        $before = $this->permissions->entries($groupId, $node->id);
        // Moderating a forum is a staff right: delegated administrators can neither grant it nor edit staff groups.
        $this->guard->assertCanSetGroupPermissions($visitor, $groupId, $values, $before);
        $this->permissions->saveEntries($groupId, $node->id, $values);
        $group = (string) $this->db->scalar('SELECT title FROM user_groups WHERE id = ?', [$groupId]);
        $this->log->record($visitor, 'node_permissions', 'node', $node->id, ['group' => $group], Changes::permissions($before, $values), $node->title);
        $this->flash($this->t('admin.permissions_saved'));
        return $this->redirectTo('admin.nodes.permissions', ['id' => $node->id], ['group' => $groupId]);
    }

    /**
     * @param list<Permission> $permissions
     * @return array<string, list<Permission>>
     */
    public static function categorize(array $permissions): array
    {
        $categories = [];
        foreach ($permissions as $permission) {
            $categories[$permission->category()][] = $permission;
        }
        return $categories;
    }

    private function form(?Node $node, NodeType $type, int $parentId): Response
    {
        return $this->render('admin/nodes/form', [
            'section' => 'nodes',
            'node' => $node,
            'type' => $type,
            'parentId' => $parentId,
            'languageNames' => $this->languages->choices(),
            'parents' => array_values(array_filter(
                $this->nodes->tree()->flatten(),
                static fn (array $e): bool => $node === null || ($e['node']->id !== $node->id),
            )),
        ]);
    }
}
