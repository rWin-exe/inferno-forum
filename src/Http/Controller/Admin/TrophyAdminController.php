<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Forum\PrefixStyle;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Trophy\Criteria;
use Inferno\Trophy\Trophy;
use Inferno\Trophy\TrophyService;
use Inferno\Validation\Field;

/** Trophies, managed by administrators who may manage members. */
#[RouteGroup(prefix: '/admin/trophies', name: 'admin.trophies', middleware: [RequireAdmin::class])]
final class TrophyAdminController extends Controller
{
    public function __construct(
        private readonly TrophyService $trophies,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        return $this->render('admin/trophies/index', [
            'section' => 'trophies',
            'trophies' => $this->trophies->all(),
            'holders' => $this->trophies->holderCounts(),
        ]);
    }

    #[Get('/create', name: '.create')]
    public function createForm(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        return $this->form(null);
    }

    #[Post('/create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $input = $this->input($request);
        $id = $this->trophies->save(null, ...$input);
        $this->log->record($visitor, 'trophy_create', 'trophy', $id, label: $input['title']);
        $this->flash($this->t('admin.trophy_saved'));
        return $this->redirectTo('admin.trophies');
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        return $this->form($this->trophies->find($id) ?? $this->notFound());
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $trophy = $this->trophies->find($id) ?? $this->notFound();
        $input = $this->input($request);
        $before = $this->log->snapshot('trophies', $trophy->id);
        $this->trophies->save($trophy->id, ...$input);
        $this->log->record($visitor, 'trophy_update', 'trophy', $trophy->id, changes: Changes::between($before, $this->log->snapshot('trophies', $trophy->id)), label: $input['title']);
        $this->flash($this->t('admin.trophy_saved'));
        return $this->redirectTo('admin.trophies');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $trophy = $this->trophies->find($id) ?? $this->notFound();
        $this->trophies->delete($trophy);
        $this->log->record($visitor, 'trophy_delete', 'trophy', $trophy->id, label: $trophy->title);
        $this->flash($this->t('admin.trophy_deleted'));
        return $this->redirectTo('admin.trophies');
    }

    /** Awards trophies now instead of on the next cron run. */
    #[Post('/award', name: '.award')]
    public function award(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminMembers);
        $count = $this->trophies->award();
        $this->log->record($visitor, 'trophy_award', 'trophy', 0, ['awarded' => $count]);
        $this->flash($this->t('admin.trophies_awarded', ['count' => $count]));
        return $this->redirectTo('admin.trophies');
    }

    private function form(?Trophy $trophy): Response
    {
        return $this->render('admin/trophies/form', [
            'section' => 'trophies',
            'trophy' => $trophy,
            'styles' => PrefixStyle::cases(),
            'icons' => Trophy::ICONS,
        ]);
    }

    /**
     * @return array{title: string, description: string, points: int, icon: string, style: PrefixStyle, criteria: Criteria, isActive: bool, displayOrder: int}
     */
    private function input(Request $request): array
    {
        $input = $this->validate($request, [
            'title' => Field::text()->required()->max(100),
            'description' => Field::text()->max(255),
            'points' => Field::int()->min(0)->max(100_000)->default(0),
            'icon' => Field::choice(Trophy::ICONS)->required(),
            'style' => Field::choice(array_column(PrefixStyle::cases(), 'value'))->required(),
            ...Criteria::rules(withTrophyPoints: false),
            'is_active' => Field::bool(),
            'display_order' => Field::int()->min(0)->max(1_000_000)->default(10),
        ]);
        return [
            'title' => $input->string('title'),
            'description' => $input->string('description'),
            'points' => $input->int('points'),
            'icon' => $input->string('icon'),
            'style' => PrefixStyle::from($input->string('style')),
            'criteria' => Criteria::fromInput($input, withTrophyPoints: false),
            'isActive' => $input->bool('is_active'),
            'displayOrder' => $input->int('display_order'),
        ];
    }
}
