<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\SetupChecklist;
use Inferno\Admin\SetupStep;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;

/**
 * The setup checklist on the dashboard: ticking a step by hand, closing the
 * list and opening it again. For full administrators, who alone see it.
 */
#[RouteGroup(prefix: '/admin/setup', name: 'admin.setup', middleware: [RequireAdmin::class])]
final class SetupController extends Controller
{
    public function __construct(private readonly SetupChecklist $checklist)
    {
    }

    #[Post('/steps/{step}', name: '.tick')]
    public function tick(Request $request, Visitor $visitor, string $step): Response
    {
        $this->authorizeFull($visitor);
        if (!SetupChecklist::canTick($step)) {
            $this->notFound();
        }
        $done = $request->bool('done');
        $this->checklist->tick($step, $done);
        $complete = array_all($this->checklist->steps(), static fn (SetupStep $step): bool => $step->done);
        $this->flash($this->t($complete ? 'setup.last_ticked' : ($done ? 'setup.ticked' : 'setup.unticked'), ['step' => $this->t('setup.' . $step)]));
        return $this->redirectTo('admin.dashboard');
    }

    #[Post('/close', name: '.close')]
    public function close(Visitor $visitor): Response
    {
        $this->authorizeFull($visitor);
        $this->checklist->close();
        $this->flash($this->t('setup.closed'));
        return $this->redirectTo('admin.dashboard');
    }

    #[Post('/open', name: '.open')]
    public function open(Visitor $visitor): Response
    {
        $this->authorizeFull($visitor);
        $this->checklist->open();
        return $this->redirectTo('admin.dashboard');
    }

    private function authorizeFull(Visitor $visitor): void
    {
        if (!$visitor->isFullAdministrator()) {
            throw new ForbiddenException();
        }
    }
}
