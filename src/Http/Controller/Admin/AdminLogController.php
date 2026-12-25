<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\User\UserRepository;

/**
 * The whole administration log, by area and administrator, with what each
 * change changed.
 */
#[RouteGroup(prefix: '/admin/log', name: 'admin.log', middleware: [RequireAdmin::class])]
final class AdminLogController extends Controller
{
    private const int PER_PAGE = 50;

    public function __construct(
        private readonly AdminLog $log,
        private readonly UserRepository $users,
    ) {
    }

    #[Get('', name: '')]
    public function index(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminLogs);
        $area = $request->string('area');
        $area = isset(AdminLog::AREAS[$area]) ? $area : null;
        $admin = trim($request->string('admin'));
        // An unknown name finds nothing rather than everything.
        $userId = $admin === '' ? null : ($this->users->findByUsername($admin)->id ?? -1);
        $page = $request->page();
        $result = $this->log->page(self::PER_PAGE, ($page - 1) * self::PER_PAGE, $area, $userId);
        return $this->render('admin/log', [
            'section' => 'log',
            'entries' => $result['entries'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'areas' => array_keys(AdminLog::AREAS),
            'area' => $area,
            'admin' => $admin,
        ]);
    }
}
