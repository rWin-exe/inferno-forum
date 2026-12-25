<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Clock;
use Inferno\Mail\BounceCollector;
use Inferno\Mail\LogTransport;
use Inferno\Mail\MailLog;
use Inferno\Mail\MailStatus;
use Inferno\Mail\Transport;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * The e-mail log: what the board sent to whom, and what came back. Full
 * administrators only, as it shows who gets which e-mails.
 */
#[RouteGroup(prefix: '/admin/mail', name: 'admin.mail', middleware: [RequireAdmin::class])]
final class MailLogController extends Controller
{
    private const int PER_PAGE = 50;
    private const int DAYS = 7;

    public function __construct(
        private readonly MailLog $log,
        private readonly BounceCollector $returned,
        private readonly Transport $transport,
        private readonly Settings $settings,
        private readonly Clock $clock,
    ) {
    }

    #[Get('', name: '')]
    public function index(Request $request, Visitor $visitor): Response
    {
        if (!$visitor->isFullAdministrator()) {
            throw new ForbiddenException($this->t('system.full_admins'));
        }
        $status = MailStatus::tryFrom($request->string('status'));
        $search = trim(mb_substr($request->string('q'), 0, 100));
        $page = $request->page();
        $result = $this->log->find($status, $search, $page, self::PER_PAGE);
        return $this->render('admin/mail', [
            'section' => 'mail',
            'entries' => $result['entries'],
            'total' => $result['total'],
            'page' => $page,
            'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'status' => $status,
            'statuses' => MailStatus::cases(),
            'search' => $search,
            'totals' => $this->log->totals($this->clock->timestamp() - self::DAYS * 86_400),
            'unreachable' => $this->log->unreachableMembers(),
            'filed' => $this->transport instanceof LogTransport,
            'mailbox' => $this->returned->hasMailbox(),
            'visit' => $this->returned->last(),
            'keptDays' => $this->settings->int(Setting::MailLogDays),
        ]);
    }
}
