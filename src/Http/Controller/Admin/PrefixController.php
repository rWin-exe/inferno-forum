<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\PrefixRepository;
use Inferno\Forum\PrefixStyle;
use Inferno\Forum\ThreadPrefix;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Validation\Field;

/**
 * Thread prefixes: managed with the forums, by administrators who may
 * manage forums.
 */
#[RouteGroup(prefix: '/admin/prefixes', name: 'admin.prefixes', middleware: [RequireAdmin::class])]
final class PrefixController extends Controller
{
    public function __construct(
        private readonly PrefixRepository $prefixes,
        private readonly NodeRepository $nodes,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        return $this->render('admin/prefixes/index', [
            'section' => 'prefixes',
            'prefixes' => array_map(fn (ThreadPrefix $p): array => [
                'prefix' => $p,
                'forums' => array_values(array_filter(array_map(fn (int $id): ?string => $this->nodes->find($id)?->title, $this->prefixes->nodeIds($p->id)))),
            ], array_values($this->prefixes->all())),
        ]);
    }

    #[Get('/create', name: '.create')]
    public function createForm(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        return $this->form(null);
    }

    #[Post('/create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $input = $this->input($request);
        $id = $this->prefixes->save(null, $input['title'], $input['style'], $input['display_order'], $input['node_ids']);
        $this->log->record($visitor, 'prefix_create', 'prefix', $id, label: $input['title']);
        $this->flash($this->t('admin.prefix_saved'));
        return $this->redirectTo('admin.prefixes');
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        return $this->form($this->prefixes->find($id) ?? $this->notFound());
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $prefix = $this->prefixes->find($id) ?? $this->notFound();
        $input = $this->input($request);
        $before = $this->logState($prefix->title, $prefix->style, $prefix->displayOrder, $this->prefixes->nodeIds($prefix->id));
        $this->prefixes->save($prefix->id, $input['title'], $input['style'], $input['display_order'], $input['node_ids']);
        $after = $this->logState($input['title'], $input['style'], $input['display_order'], $input['node_ids']);
        $this->log->record($visitor, 'prefix_update', 'prefix', $prefix->id, changes: Changes::between($before, $after), label: $input['title']);
        $this->flash($this->t('admin.prefix_saved'));
        return $this->redirectTo('admin.prefixes');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $prefix = $this->prefixes->find($id) ?? $this->notFound();
        $this->prefixes->delete($prefix->id);
        $this->log->record($visitor, 'prefix_delete', 'prefix', $prefix->id, label: $prefix->title);
        $this->flash($this->t('admin.prefix_deleted'));
        return $this->redirectTo('admin.prefixes');
    }

    private function form(?ThreadPrefix $prefix): Response
    {
        return $this->render('admin/prefixes/form', [
            'section' => 'prefixes',
            'prefix' => $prefix,
            'styles' => PrefixStyle::cases(),
            'forums' => $this->nodes->tree()->flatten(),
            'selected' => $prefix === null ? [] : $this->prefixes->nodeIds($prefix->id),
        ]);
    }

    /**
     * @return array{title: string, style: PrefixStyle, display_order: int, node_ids: list<int>}
     */
    private function input(Request $request): array
    {
        $input = $this->validate($request, [
            'title' => Field::text()->required()->max(50),
            'style' => Field::choice(array_column(PrefixStyle::cases(), 'value'))->required(),
            'display_order' => Field::int()->min(0)->max(1_000_000)->default(0),
            'node_ids' => Field::intList(),
        ]);
        $forums = array_values(array_filter(
            $input->ints('node_ids'),
            fn (mixed $id): bool => $this->nodes->find((int) $id)?->type === NodeType::Forum,
        ));
        return [
            'title' => $input->string('title'),
            'style' => PrefixStyle::from($input->string('style')),
            'display_order' => $input->int('display_order'),
            'node_ids' => array_map(intval(...), $forums),
        ];
    }

    /**
     * The prefix as the admin log compares it, with the forums it is offered in by title.
     *
     * @param list<int> $nodeIds
     * @return array<string, mixed>
     */
    private function logState(string $title, PrefixStyle $style, int $displayOrder, array $nodeIds): array
    {
        $forums = array_map(fn (int $id): string => $this->nodes->find($id)->title ?? '#' . $id, $nodeIds);
        sort($forums);
        return ['title' => $title, 'style' => $style->value, 'display_order' => $displayOrder, 'forums' => $forums];
    }
}
