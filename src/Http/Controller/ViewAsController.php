<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Admin\AdminLog;
use Inferno\Auth\ViewAs;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Middleware\ViewAsGuard;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Post;
use Inferno\Support\Value;
use Inferno\User\SystemGroup;

/**
 * Starts and ends looking at the board as a group or as guests.
 */
final class ViewAsController extends Controller
{
    public function __construct(
        private readonly ViewAs $viewAs,
        private readonly Connection $db,
        private readonly AdminLog $log,
    ) {
    }

    #[Post('/admin/view-as', name: 'admin.view-as', middleware: [RequireAdmin::class])]
    public function start(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminGroups);
        $groupId = $request->string('group') === 'guest' ? SystemGroup::Guest->value : $request->int('group');
        $title = $this->db->scalar('SELECT title FROM user_groups WHERE id = ?', [$groupId]);
        if ($title === null) {
            $this->notFound();
        }
        $label = Value::string($title);
        $this->viewAs->start($visitor->session, $visitor->id, $groupId === SystemGroup::Guest->value ? [] : [$groupId], $label);
        $this->log->record($visitor, 'view_as_start', 'group', $groupId, label: $label);
        return $this->redirectTo('home');
    }

    #[Post('/view-as/stop', name: ViewAsGuard::STOP_ROUTE)]
    public function stop(Visitor $visitor): Response
    {
        $this->viewAs->stop($visitor->session);
        $this->flash($this->t('view_as.stopped'));
        // Back where looking through someone else's eyes usually starts.
        return $this->redirectTo('admin.permissions.explain');
    }
}
