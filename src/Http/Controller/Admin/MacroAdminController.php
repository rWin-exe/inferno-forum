<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\PrefixRepository;
use Inferno\Forum\SuggestionStatus;
use Inferno\Forum\TagService;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Moderation\Macro;
use Inferno\Moderation\MacroPresenter;
use Inferno\Moderation\Macros;
use Inferno\Moderation\MacroSteps;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Validation\Field;

/**
 * Moderation macros: written by administrators who may manage forums, run
 * by moderators from a thread's menu or on several selected threads.
 */
#[RouteGroup(prefix: '/admin/macros', name: 'admin.macros', middleware: [RequireAdmin::class])]
final class MacroAdminController extends Controller
{
    public function __construct(
        private readonly Macros $macros,
        private readonly MacroPresenter $presenter,
        private readonly NodeRepository $nodes,
        private readonly PrefixRepository $prefixes,
        private readonly TagService $tags,
        private readonly Settings $settings,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        return $this->render('admin/macros/index', [
            'section' => 'macros',
            'macros' => array_map(fn (Macro $macro): array => [
                'macro' => $macro,
                'steps' => $this->presenter->steps($macro->steps),
                'forums' => $this->presenter->forums($macro),
            ], $this->macros->all()),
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
        $id = $this->macros->save(null, $input['title'], $input['description'], $input['node_ids'], $input['steps'], $input['display_order']);
        $this->log->record($visitor, 'macro_create', 'macro', $id, label: $input['title']);
        $this->flash($this->t('macros.saved'));
        return $this->redirectTo('admin.macros');
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        return $this->form($this->macros->find($id) ?? $this->notFound());
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $macro = $this->macros->find($id) ?? $this->notFound();
        $input = $this->input($request);
        $this->macros->save($macro->id, $input['title'], $input['description'], $input['node_ids'], $input['steps'], $input['display_order']);
        $this->log->record($visitor, 'macro_update', 'macro', $macro->id, changes: Changes::between(
            $this->logState($macro->title, $macro->description, $macro->nodeIds, $macro->steps),
            $this->logState($input['title'], $input['description'], $input['node_ids'], $input['steps']),
        ), label: $input['title']);
        $this->flash($this->t('macros.saved'));
        return $this->redirectTo('admin.macros');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminNodes);
        $macro = $this->macros->find($id) ?? $this->notFound();
        $this->macros->delete($macro->id);
        $this->log->record($visitor, 'macro_delete', 'macro', $macro->id, label: $macro->title);
        $this->flash($this->t('macros.deleted'));
        return $this->redirectTo('admin.macros');
    }

    private function form(?Macro $macro): Response
    {
        return $this->render('admin/macros/form', [
            'section' => 'macros',
            'macro' => $macro,
            'forums' => $this->nodes->tree()->flatten(),
            'prefixes' => array_values($this->prefixes->all()),
            'statuses' => SuggestionStatus::settable(),
            'tagsAllowed' => $this->settings->int(Setting::MaxTagsPerThread) > 0,
            'maxLength' => $this->settings->int(Setting::MaxMessageLength),
        ]);
    }

    /**
     * @return array{title: string, description: string, display_order: int, node_ids: list<int>, steps: MacroSteps}
     */
    private function input(Request $request): array
    {
        $input = $this->validate($request, [
            'title' => Field::text()->required()->max(100),
            'description' => Field::text()->max(255),
            'display_order' => Field::int()->min(0)->max(1_000_000)->default(0),
            'node_ids' => Field::intList(),
            'move_to' => Field::int()->min(0)->default(0),
            'prefix' => Field::text()->max(10),
            'tags' => Field::text()->max(500),
            'sticky' => Field::choice(['', '1', '0']),
            'sunk' => Field::choice(['', '1', '0']),
            'status' => Field::choice(['', ...array_map(static fn (SuggestionStatus $s): string => $s->value, SuggestionStatus::settable())]),
            'reply' => Field::textarea()->max($this->settings->int(Setting::MaxMessageLength)),
            'locked' => Field::choice(['', '1', '0']),
        ]);
        $isForum = fn (int $id): bool => $this->nodes->find($id)?->type === NodeType::Forum;
        $moveTo = $input->int('move_to');
        if ($moveTo > 0 && !$isForum($moveTo)) {
            throw new ValidationException(['move_to' => $this->t('moderation.error_forum')]);
        }
        $prefix = $input->string('prefix');
        $prefixId = $prefix === '' ? null : (int) $prefix;
        if ($prefixId !== null && $prefixId > 0 && $this->prefixes->find($prefixId) === null) {
            throw new ValidationException(['prefix' => $this->t('prefixes.error_invalid')]);
        }
        $steps = new MacroSteps(
            moveTo: $moveTo,
            prefixId: $prefixId,
            tags: $this->tags->parse($input->string('tags')),
            sticky: $input->string('sticky') === '' ? null : $input->string('sticky') === '1',
            reply: trim($input->string('reply')),
            locked: $input->string('locked') === '' ? null : $input->string('locked') === '1',
            sunk: $input->string('sunk') === '' ? null : $input->string('sunk') === '1',
            status: SuggestionStatus::tryFrom($input->string('status')),
        );
        if ($steps->isEmpty()) {
            throw new ValidationException(['steps' => $this->t('macros.error_empty')]);
        }
        return [
            'title' => $input->string('title'),
            'description' => $input->string('description'),
            'display_order' => $input->int('display_order'),
            'node_ids' => array_values(array_filter($input->ints('node_ids'), $isForum)),
            'steps' => $steps,
        ];
    }

    /**
     * The macro as the admin log compares it.
     *
     * @param list<int> $nodeIds
     * @return array<string, mixed>
     */
    private function logState(string $title, string $description, array $nodeIds, MacroSteps $steps): array
    {
        $forums = array_map(fn (int $id): string => $this->nodes->find($id)->title ?? '#' . $id, $nodeIds);
        sort($forums);
        return ['title' => $title, 'description' => $description, 'forums' => $forums, 'steps' => $this->presenter->steps($steps)];
    }
}
