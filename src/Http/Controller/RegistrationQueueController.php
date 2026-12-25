<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Moderation\RegistrationQueue;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * The registrations that wait for the team: who applied, what they wrote,
 * and the decision.
 */
#[RouteGroup(prefix: '/mod/registrations', name: 'mod.registrations', middleware: [RequireMember::class])]
final class RegistrationQueueController extends Controller
{
    public function __construct(
        private readonly RegistrationQueue $queue,
        private readonly Settings $settings,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::ModApproveRegistrations);
        return $this->render('mod/registrations', [
            'pending' => $this->queue->pending($visitor),
            'count' => $this->queue->count(),
            'approvalOn' => $this->settings->bool(Setting::ApproveRegistrations),
            'reasonMax' => RegistrationQueue::REASON_MAX,
        ]);
    }

    #[Post('/{id:int}/approve', name: '.approve')]
    public function approve(Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::ModApproveRegistrations);
        $member = $this->queue->approve($visitor, $id);
        $this->flash(
            $member !== null ? $this->t('moderation.registration_approved', ['name' => $member->username]) : $this->t('moderation.registration_gone'),
            $member !== null ? 'success' : 'error',
        );
        return $this->redirectTo('mod.registrations');
    }

    #[Post('/{id:int}/reject', name: '.reject')]
    public function reject(Request $request, Visitor $visitor, int $id): Response
    {
        $visitor->authorize(Permission::ModApproveRegistrations);
        $member = $this->queue->reject($visitor, $id, $request->string('reason'));
        $this->flash(
            $member !== null ? $this->t('moderation.registration_rejected', ['name' => $member->username]) : $this->t('moderation.registration_gone'),
            $member !== null ? 'success' : 'error',
        );
        return $this->redirectTo('mod.registrations');
    }
}
