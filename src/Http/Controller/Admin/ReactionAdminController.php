<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Reaction\Reaction;
use Inferno\Reaction\ReactionCatalogue;
use Inferno\Reaction\ReactionRepository;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Validation\Field;

/** The reactions members can give, managed by administrators who may change settings. */
#[RouteGroup(prefix: '/admin/reactions', name: 'admin.reactions', middleware: [RequireAdmin::class])]
final class ReactionAdminController extends Controller
{
    public function __construct(
        private readonly ReactionRepository $reactions,
        private readonly ReactionCatalogue $catalogue,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $all = $this->reactions->all();
        return $this->render('admin/reactions/index', [
            'section' => 'reactions',
            'reactions' => array_values($all),
            'uses' => $this->catalogue->usage(),
            'offered' => count($this->reactions->active()),
            'max' => ReactionCatalogue::MAX_ACTIVE,
        ]);
    }

    #[Get('/create', name: '.create')]
    public function createForm(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->form(null);
    }

    #[Post('/create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $input = $this->input($request);
        $id = $this->catalogue->create($input);
        $this->log->record($visitor, 'reaction_create', 'reaction', $id, ['weight' => $input['weight']], label: $input['emoji'] . ' ' . $input['title']);
        $this->flash($this->t('reactions.saved'));
        return $this->redirectTo('admin.reactions');
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->form($this->find($id));
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $reaction = $this->find($id);
        $input = $this->input($request);
        $rescoring = $this->catalogue->update($reaction, $input);
        $changes = Changes::between(
            ['title' => $reaction->title, 'emoji' => $reaction->emoji, 'weight' => $reaction->weight(), 'display_order' => $reaction->displayOrder],
            ['title' => $input['title'], 'emoji' => $input['emoji'], 'weight' => $input['weight'], 'display_order' => $input['displayOrder']],
        );
        if ($changes !== []) {
            $this->log->record($visitor, 'reaction_update', 'reaction', $reaction->id, changes: $changes, label: $input['emoji'] . ' ' . $input['title']);
        }
        $this->flash($this->t($rescoring ? 'reactions.saved_rescoring' : 'reactions.saved'));
        return $this->redirectTo('admin.reactions');
    }

    #[Post('/{id:int}/retire', name: '.retire')]
    public function retire(Visitor $visitor, int $id): Response
    {
        return $this->setActive($visitor, $id, false);
    }

    #[Post('/{id:int}/restore', name: '.restore')]
    public function restore(Visitor $visitor, int $id): Response
    {
        return $this->setActive($visitor, $id, true);
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $reaction = $this->find($id);
        $this->catalogue->delete($reaction);
        $this->log->record($visitor, 'reaction_delete', 'reaction', $reaction->id, label: $reaction->emoji . ' ' . $reaction->title);
        $this->flash($this->t('reactions.deleted'));
        return $this->redirectTo('admin.reactions');
    }

    private function setActive(Visitor $visitor, int $id, bool $active): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $reaction = $this->find($id);
        if ($reaction->isActive !== $active) {
            $this->catalogue->setActive($reaction, $active);
            $this->log->record($visitor, $active ? 'reaction_restore' : 'reaction_retire', 'reaction', $reaction->id, label: $reaction->emoji . ' ' . $reaction->title);
        }
        $this->flash($this->t($active ? 'reactions.restored' : 'reactions.retired'));
        return $this->redirectTo('admin.reactions');
    }

    private function find(int $id): Reaction
    {
        return $this->reactions->all()[$id] ?? $this->notFound();
    }

    private function form(?Reaction $reaction): Response
    {
        return $this->render('admin/reactions/form', [
            'section' => 'reactions',
            'reaction' => $reaction,
            'weights' => array_keys(Reaction::WEIGHTS),
            'maxTitle' => ReactionCatalogue::MAX_TITLE,
        ]);
    }

    /**
     * @return array{title: string, emoji: string, weight: string, displayOrder: int}
     */
    private function input(Request $request): array
    {
        $input = $this->validate($request, [
            'title' => Field::text()->required()->max(ReactionCatalogue::MAX_TITLE),
            'emoji' => Field::text()->required()->max(64),
            'weight' => Field::choice(array_keys(Reaction::WEIGHTS))->required(),
            'display_order' => Field::int()->min(0)->max(1_000_000)->default(10),
        ]);
        return [
            'title' => $input->string('title'),
            'emoji' => $input->string('emoji'),
            'weight' => $input->string('weight'),
            'displayOrder' => $input->int('display_order'),
        ];
    }
}
