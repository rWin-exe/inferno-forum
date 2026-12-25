<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Layout\Audience;
use Inferno\Layout\Block;
use Inferno\Layout\BlockEditor;
use Inferno\Layout\BlockKind;
use Inferno\Layout\BlockPlace;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Validation\Field;

/** The blocks around the forum list. */
#[RouteGroup(prefix: '/admin/blocks', name: 'admin.blocks', middleware: [RequireAdmin::class])]
final class BlockAdminController extends Controller
{
    public function __construct(
        private readonly BlockEditor $editor,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $places = [];
        foreach (BlockPlace::cases() as $place) {
            $places[$place->value] = $this->editor->in($place);
        }
        return $this->render('admin/blocks/index', [
            'section' => 'blocks',
            'places' => $places,
            'missing' => $this->editor->missing(),
        ]);
    }

    #[Get('/create/{kind:slug}', name: '.create')]
    public function createForm(Visitor $visitor, string $kind): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->form(null, $this->newKind($kind));
    }

    #[Post('/create/{kind:slug}')]
    public function create(Request $request, Visitor $visitor, string $kind): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $kind = $this->newKind($kind);
        $input = $this->input($request, $kind);
        $id = $this->editor->save(null, $input['place'], $kind, $input['title'], $input['body'], $input['items'], $input['audience'], $input['active']);
        $this->log->record($visitor, 'block_create', 'block', $id, ['place' => $input['place']->value], label: $this->name($kind, $input['title']));
        $this->flash($this->t('layout.block_saved'));
        return $this->redirectTo('admin.blocks');
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $block = $this->editor->find($id) ?? $this->notFound();
        return $this->form($block, $block->kind);
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $block = $this->editor->find($id) ?? $this->notFound();
        $input = $this->input($request, $block->kind);
        $before = $this->log->snapshot('blocks', $id);
        $this->editor->save($block, $input['place'], $block->kind, $input['title'], $input['body'], $input['items'], $input['audience'], $input['active']);
        $this->log->record($visitor, 'block_update', 'block', $id, changes: Changes::between($before, $this->log->snapshot('blocks', $id)), label: $this->name($block->kind, $input['title']));
        $this->flash($this->t('layout.block_saved'));
        return $this->redirectTo('admin.blocks');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $block = $this->editor->find($id) ?? $this->notFound();
        $this->editor->delete($block);
        $this->log->record($visitor, 'block_delete', 'block', $id, ['place' => $block->place->value], label: $this->name($block->kind, $block->title));
        $this->flash($this->t('layout.block_deleted'));
        return $this->redirectTo('admin.blocks');
    }

    #[Post('/{id:int}/move', name: '.move')]
    public function move(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $block = $this->editor->find($id) ?? $this->notFound();
        if ($this->editor->move($block, $request->string('direction') === 'up')) {
            $this->log->record($visitor, 'block_order', details: ['place' => $block->place->value]);
        }
        return $this->redirect($this->url('admin.blocks', [], [], 'place-' . $block->place->value));
    }

    private function newKind(string $kind): BlockKind
    {
        $kind = BlockKind::tryFrom(str_replace('-', '_', $kind));
        return $kind !== null && in_array($kind, $this->editor->missing(), true) ? $kind : $this->notFound();
    }

    private function form(?Block $block, BlockKind $kind): Response
    {
        return $this->render('admin/blocks/form', [
            'section' => 'blocks',
            'block' => $block,
            'kind' => $kind,
            'audiences' => Audience::cases(),
            'maxItems' => BlockEditor::MAX_ITEMS,
            'maxLength' => BlockEditor::MAX_LENGTH,
        ]);
    }

    /**
     * @return array{place: BlockPlace, title: string, body: string, items: int, audience: Audience, active: bool}
     */
    private function input(Request $request, BlockKind $kind): array
    {
        $input = $this->validate($request, [
            'place' => Field::choice(array_column($kind->places(), 'value'))->required(),
            'title' => Field::text()->max(100),
            'message' => $kind === BlockKind::Text ? Field::textarea()->required()->max(BlockEditor::MAX_LENGTH) : Field::textarea(),
            'items' => Field::int()->default(5)->min(1)->max(BlockEditor::MAX_ITEMS),
            'audience' => Field::choice(array_column(Audience::cases(), 'value'))->required(),
            'active' => Field::bool(),
        ]);
        return [
            'place' => BlockPlace::from($input->string('place')),
            'title' => $input->string('title'),
            'body' => $input->string('message'),
            'items' => $input->int('items'),
            'audience' => Audience::from($input->string('audience')),
            'active' => $input->bool('active'),
        ];
    }

    private function name(BlockKind $kind, string $title): string
    {
        return $title !== '' ? $title : $this->t('layout.kind_' . $kind->value);
    }
}
