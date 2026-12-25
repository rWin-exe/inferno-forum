<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\Changes;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Trophy\Criteria;
use Inferno\Trophy\Promotion;
use Inferno\Trophy\PromotionService;
use Inferno\Validation\Field;

/** Automatic promotions, managed by administrators who may manage groups. */
#[RouteGroup(prefix: '/admin/promotions', name: 'admin.promotions', middleware: [RequireAdmin::class])]
final class PromotionAdminController extends Controller
{
    public function __construct(
        private readonly PromotionService $promotions,
        private readonly AdminLog $log,
        private readonly Connection $db,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        return $this->render('admin/promotions/index', [
            'section' => 'promotions',
            'promotions' => $this->promotions->all(),
            'groups' => array_map(strval(...), $this->db->intPairs('SELECT id, title FROM user_groups')),
            'counts' => array_map(intval(...), $this->db->intPairs('SELECT promotion_id, COUNT(*) FROM user_promotions GROUP BY promotion_id')),
            'recent' => $this->promotions->recent(),
        ]);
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
        $id = $this->promotions->save(null, ...$input);
        $this->log->record($visitor, 'promotion_create', 'promotion', $id, label: (string) $input['title']);
        $this->flash($this->t('admin.promotion_saved'));
        return $this->redirectTo('admin.promotions');
    }

    #[Get('/{id:int}/edit', name: '.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        return $this->form($this->promotions->find($id) ?? $this->notFound());
    }

    #[Post('/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $promotion = $this->promotions->find($id) ?? $this->notFound();
        $input = $this->input($request);
        $before = $this->logState($promotion->id);
        $this->promotions->save($promotion->id, ...$input);
        $this->log->record($visitor, 'promotion_update', 'promotion', $promotion->id, changes: Changes::between($before, $this->logState($promotion->id)), label: (string) $input['title']);
        $this->flash($this->t('admin.promotion_saved'));
        return $this->redirectTo('admin.promotions');
    }

    #[Post('/{id:int}/delete', name: '.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $promotion = $this->promotions->find($id) ?? $this->notFound();
        $this->promotions->delete($promotion);
        $this->log->record($visitor, 'promotion_delete', 'promotion', $promotion->id, label: $promotion->title);
        $this->flash($this->t('admin.promotion_deleted'));
        return $this->redirectTo('admin.promotions');
    }

    /** Applies the promotions now instead of on the next cron run. */
    #[Post('/run', name: '.run')]
    public function run(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $count = $this->promotions->run();
        $this->log->record($visitor, 'promotion_run', 'promotion', 0, ['changes' => $count]);
        $this->flash($this->t('admin.promotions_applied', ['count' => $count]));
        return $this->redirectTo('admin.promotions');
    }

    private function form(?Promotion $promotion): Response
    {
        return $this->render('admin/promotions/form', [
            'section' => 'promotions',
            'promotion' => $promotion,
            'groups' => $this->promotions->eligibleGroups(),
        ]);
    }

    /**
     * @return array{title: string, groupId: int, criteria: Criteria, isActive: bool}
     */
    private function input(Request $request): array
    {
        $input = $this->validate($request, [
            'title' => Field::text()->required()->max(100),
            'group_id' => Field::int()->required(),
            ...Criteria::rules(withTrophyPoints: true),
            'is_active' => Field::bool(),
        ]);
        $criteria = Criteria::fromInput($input, withTrophyPoints: true);
        $errors = [];
        if (!isset($this->promotions->eligibleGroups()[$input->int('group_id')])) {
            $errors['group_id'] = $this->t('admin.promotion_group_invalid');
        }
        if ($criteria->isEmpty()) {
            // Without any criterion every member would be promoted.
            $errors['min_messages'] = $this->t('admin.promotion_needs_criteria');
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return ['title' => $input->string('title'), 'groupId' => $input->int('group_id'), 'criteria' => $criteria, 'isActive' => $input->bool('is_active')];
    }

    /**
     * The promotion as the admin log compares it, with the group by title.
     *
     * @return array<string, mixed>
     */
    private function logState(int $id): array
    {
        $state = $this->log->snapshot('promotions', $id);
        $state['group'] = (string) $this->db->scalar('SELECT title FROM user_groups WHERE id = ?', [(int) ($state['group_id'] ?? 0)]);
        unset($state['group_id']);
        return $state;
    }
}
