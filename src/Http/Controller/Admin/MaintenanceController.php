<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\System\MaintenanceMode;

/**
 * Closing the board for maintenance, with a message and when it is expected
 * back, and a preview of what visitors see meanwhile.
 */
#[RouteGroup(prefix: '/admin/maintenance', name: 'admin.maintenance', middleware: [RequireAdmin::class])]
final class MaintenanceController extends Controller
{
    public function __construct(
        private readonly MaintenanceMode $maintenance,
        private readonly AdminLog $log,
        private readonly Clock $clock,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        return $this->render('admin/maintenance', [
            'section' => 'maintenance',
            'closed' => $this->maintenance->isOn(),
            'message' => $this->maintenance->message(),
            'reopensAt' => $this->maintenance->reopensAt(),
            'now' => $this->clock->timestamp(),
            'durations' => MaintenanceMode::DURATIONS,
            'maxMessage' => MaintenanceMode::MAX_MESSAGE,
        ]);
    }

    #[Post('', name: '.save')]
    public function save(Request $request, Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $closed = $request->bool('closed');
        $message = $request->string('message');
        if (mb_strlen(trim($message)) > MaintenanceMode::MAX_MESSAGE) {
            throw new ValidationException(['message' => $this->t('maintenance.error_message_long', ['max' => MaintenanceMode::MAX_MESSAGE])]);
        }
        $choice = $request->string('duration', 'keep');
        $duration = match (true) {
            $choice === 'none', $choice === 'keep' => $choice,
            in_array((int) $choice, MaintenanceMode::DURATIONS, true) => (int) $choice,
            default => 'keep',
        };
        $wasClosed = $this->maintenance->isOn();
        $changes = $this->maintenance->set($closed, $message, $duration);
        if ($changes !== []) {
            $action = match (true) {
                $closed && !$wasClosed => 'maintenance_on',
                !$closed && $wasClosed => 'maintenance_off',
                default => 'maintenance_update',
            };
            $this->log->record($visitor, $action, changes: $changes);
        }
        $this->flash($this->t($closed ? ($wasClosed ? 'maintenance.saved' : 'maintenance.closed_now') : ($wasClosed ? 'maintenance.opened_now' : 'maintenance.saved')));
        return $this->redirectTo('admin.maintenance');
    }

    /** The page visitors see while the board is closed, as a guest sees it. */
    #[Get('/preview', name: '.preview')]
    public function preview(Visitor $visitor): Response
    {
        $visitor->authorize(Permission::AdminSettings);
        $reopensAt = $this->maintenance->reopensAt();
        $message = $this->maintenance->message();
        $response = $this->render('errors/closed', [
            'status' => 503,
            'message' => $message !== '' ? $message : $this->t('errors.message_503'),
            'reference' => null,
            'reopensAt' => $reopensAt !== null && $reopensAt > $this->clock->timestamp() ? $reopensAt : null,
            'preview' => true,
        ]);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
