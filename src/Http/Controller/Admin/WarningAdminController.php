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
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Validation\Field;
use Inferno\Warning\WarningPreset;
use Inferno\Warning\WarningRules;
use Inferno\Warning\WarningService;
use Inferno\Warning\WarningStep;

/** Prepared warning reasons and the steps warning points lead to, for administrators who may change settings. */
#[RouteGroup(prefix: '/admin/warnings', name: 'admin.warnings', middleware: [RequireAdmin::class])]
final class WarningAdminController extends Controller
{
    public function __construct(
        private readonly WarningRules $rules,
        private readonly AdminLog $log,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->render('admin/warnings/index', [
            'section' => 'warnings',
            'presets' => $this->rules->presets(),
            'steps' => $this->rules->steps(),
            'actions' => WarningStep::ACTIONS,
            'durations' => WarningStep::DURATIONS,
            'maxStepPoints' => WarningRules::MAX_STEP_POINTS,
            'maxDays' => WarningRules::MAX_DAYS,
        ]);
    }

    #[Get('/presets/create', name: '.preset.create')]
    public function createForm(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->form(null);
    }

    #[Post('/presets/create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $input = $this->input($request);
        $id = $this->rules->savePreset(null, $input);
        $this->log->record($visitor, 'warning_preset_create', 'warning_preset', $id, ['points' => $input['points'], 'expiry_days' => $input['expiryDays']], label: $input['title']);
        $this->flash($this->t('warnings.preset_saved'));
        return $this->redirectTo('admin.warnings');
    }

    #[Get('/presets/{id:int}/edit', name: '.preset.edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->form($this->preset($id));
    }

    #[Post('/presets/{id:int}/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $preset = $this->preset($id);
        $input = $this->input($request);
        $this->rules->savePreset($preset, $input);
        $changes = Changes::between(
            ['title' => $preset->title, 'points' => $preset->points, 'expiry_days' => $preset->expiryDays, 'member_message' => $preset->memberMessage, 'display_order' => $preset->displayOrder],
            ['title' => $input['title'], 'points' => $input['points'], 'expiry_days' => $input['expiryDays'], 'member_message' => $input['memberMessage'], 'display_order' => $input['displayOrder']],
        );
        if ($changes !== []) {
            $this->log->record($visitor, 'warning_preset_update', 'warning_preset', $preset->id, changes: $changes, label: $input['title']);
        }
        $this->flash($this->t('warnings.preset_saved'));
        return $this->redirectTo('admin.warnings');
    }

    #[Post('/presets/{id:int}/delete', name: '.preset.delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $preset = $this->preset($id);
        $this->rules->deletePreset($preset);
        $this->log->record($visitor, 'warning_preset_delete', 'warning_preset', $preset->id, label: $preset->title);
        $this->flash($this->t('warnings.preset_deleted'));
        return $this->redirectTo('admin.warnings');
    }

    #[Post('/steps', name: '.step.create')]
    public function addStep(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $points = $request->int('points');
        $action = $request->string('action');
        $duration = $request->string('duration');
        $days = $request->int('days');
        $id = $this->rules->addStep($points, $action, $duration, $days);
        $this->log->record($visitor, 'warning_step_create', 'warning_step', $id, ['points' => $points, 'consequence' => $action, 'duration' => $duration, 'days' => $duration === 'days' ? $days : 0]);
        $this->flash($this->t('warnings.step_added'));
        return $this->redirectTo('admin.warnings', fragment: 'steps');
    }

    #[Post('/steps/{id:int}/delete', name: '.step.delete')]
    public function deleteStep(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $step = $this->rules->step($id) ?? $this->notFound();
        $this->rules->deleteStep($step);
        $this->log->record($visitor, 'warning_step_delete', 'warning_step', $step->id, ['points' => $step->points, 'consequence' => $step->action, 'duration' => $step->duration, 'days' => $step->days]);
        $this->flash($this->t('warnings.step_deleted'));
        return $this->redirectTo('admin.warnings', fragment: 'steps');
    }

    private function preset(int $id): WarningPreset
    {
        return $this->rules->preset($id) ?? $this->notFound();
    }

    private function form(?WarningPreset $preset): Response
    {
        return $this->render('admin/warnings/preset', [
            'section' => 'warnings',
            'preset' => $preset,
            'maxTitle' => WarningRules::MAX_TITLE,
            'maxPoints' => WarningService::MAX_POINTS,
            'maxDays' => WarningRules::MAX_DAYS,
            'maxMessage' => WarningRules::MAX_MESSAGE,
        ]);
    }

    /**
     * @return array{title: string, points: int, expiryDays: int, memberMessage: string, displayOrder: int}
     */
    private function input(Request $request): array
    {
        $input = $this->validate($request, [
            'title' => Field::text()->required()->max(WarningRules::MAX_TITLE),
            'points' => Field::int()->min(0)->max(WarningService::MAX_POINTS)->default(1),
            'expiry_days' => Field::int()->min(0)->max(WarningRules::MAX_DAYS)->default(0),
            'member_message' => Field::textarea()->max(WarningRules::MAX_MESSAGE),
            'display_order' => Field::int()->min(0)->max(1_000_000)->default(10),
        ]);
        return [
            'title' => $input->string('title'),
            'points' => $input->int('points'),
            'expiryDays' => $input->int('expiry_days'),
            'memberMessage' => $input->string('member_message'),
            'displayOrder' => $input->int('display_order'),
        ];
    }
}
