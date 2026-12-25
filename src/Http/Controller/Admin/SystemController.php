<?php

declare(strict_types=1);

namespace Inferno\Http\Controller\Admin;

use Inferno\Admin\AdminLog;
use Inferno\Admin\SetupChecklist;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Paths;
use Inferno\Mail\LogTransport;
use Inferno\Mail\Mailer;
use Inferno\Mail\Transport;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Logger;
use Inferno\Support\TimeLimit;
use Inferno\System\BackgroundTasks;
use Inferno\System\CronAddress;
use Inferno\System\LogReader;
use Inferno\System\RunBy;
use Inferno\System\SystemCheck;
use Inferno\System\SystemState;
use Throwable;
use Time\Duration;

/**
 * System status: the checks of SystemCheck, the background tasks with how
 * each last went, a test e-mail, and the newest warnings and errors from
 * the log. Full administrators only: the log can contain server paths and
 * details of failed requests.
 */
#[RouteGroup(prefix: '/admin/system', name: 'admin.system', middleware: [RequireAdmin::class])]
final class SystemController extends Controller
{
    public function __construct(
        private readonly SystemCheck $checks,
        private readonly LogReader $logs,
        private readonly BackgroundTasks $tasks,
        private readonly RateLimiter $limiter,
        private readonly AdminLog $log,
        private readonly Mailer $mailer,
        private readonly Transport $transport,
        private readonly Settings $settings,
        private readonly Logger $logger,
        private readonly Paths $paths,
        private readonly SystemState $state,
        private readonly SetupChecklist $setup,
        private readonly Clock $clock,
        private readonly CronAddress $cron,
        #[FromConfig('cron.container_interval')] private readonly ?int $containerInterval = null,
    ) {
    }

    #[Get('', name: '')]
    public function show(Request $request, Visitor $visitor): Response
    {
        $this->authorizeFull($visitor);
        $groups = $this->checks->run($request);
        return $this->render('admin/system', [
            'section' => 'system',
            'groups' => $groups,
            'summary' => SystemCheck::summary($groups),
            'tasks' => array_keys(BackgroundTasks::TASKS),
            'report' => $this->tasks->report(),
            'entries' => $this->logs->recent(),
            'mailAddress' => $visitor->user->email ?? '',
            'mailLogged' => $this->transport instanceof LogTransport,
            'settingsFile' => $this->paths->relative($this->paths->localConfig),
            'setupClosed' => $this->setup->isClosed(),
            // In the container image they run by themselves.
            'cronAddress' => $this->containerInterval === null ? $this->cron->url() : null,
            'cronCommand' => '*/5 * * * * php ' . escapeshellarg($this->paths->base('bin/inferno')) . ' cron',
        ]);
    }

    /**
     * Runs one background task, or all of them, now. Cron runs them anyway;
     * this is for when an administrator needs a result at once (promotions
     * after changing them) or cron is not set up yet.
     */
    #[Post('/tasks', name: '.tasks')]
    public function runTasks(Request $request, Visitor $visitor): Response
    {
        $this->authorizeFull($visitor);
        $task = $request->string('task');
        $only = $task === 'all' ? null : $task;
        if ($only !== null && !isset(BackgroundTasks::TASKS[$only])) {
            $this->notFound();
        }
        $this->throttle(RateLimiter::bucket('admin-tasks', (string) $visitor->id), 10);
        // Queued jobs get a time limit of their own; the rest is cleanup work that ends.
        TimeLimit::extend(300);
        $results = $this->tasks->run($only, RunBy::Hand);
        if ($results === null) {
            $this->flash($this->t('system.tasks_busy'), 'error');
            return $this->backToTasks();
        }
        $items = array_sum(array_column($results, 'count'));
        $failed = count(array_filter($results, static fn (array $result): bool => $result['failed']));
        $this->log->record($visitor, 'cron_run', details: array_filter(['tasks' => $task, 'items' => $items, 'failed' => $failed]));
        if ($failed > 0) {
            $this->flash($this->t('system.tasks_failed', ['count' => $failed]), 'error');
        } elseif ($only !== null) {
            $this->flash($this->t('system.task_done', ['task' => $this->t('system.task_' . $only), 'count' => $items, 'ms' => $results[$only]['ms']]));
        } else {
            $this->flash($this->t('system.tasks_done', ['tasks' => count($results), 'count' => $items, 'seconds' => round(array_sum(array_column($results, 'ms')) / 1000, 1)]));
        }
        return $this->backToTasks();
    }

    /**
     * Sends a short e-mail to the administrator's own address straight away
     * (not through the queue), so that a wrong mail setup shows its error here.
     */
    #[Post('/test-mail', name: '.test-mail')]
    public function testMail(Visitor $visitor): Response
    {
        $this->authorizeFull($visitor);
        $user = $visitor->user ?? throw new ForbiddenException();
        $this->throttle(RateLimiter::bucket('admin-test-mail', (string) $visitor->id), 5);
        $board = $this->settings->string(Setting::BoardTitle);
        $error = null;
        try {
            $this->mailer->send($user->email, $this->t('emails.test_subject', ['board' => $board]), 'test', [
                'name' => $user->username,
                'board_name' => $board,
            ], $user->username);
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
            $this->logger->warning('The test e-mail could not be sent: ' . $e->getMessage(), ['exception' => $e]);
        }
        $this->log->record($visitor, 'mail_test', details: ['sent' => $error === null]);
        // For the setup checklist: an e-mail only written to a file shows nothing.
        if ($error === null && !$this->transport instanceof LogTransport) {
            $this->state->set(SystemState::MAIL_ACCEPTED_AT, (string) $this->clock->timestamp());
        } else {
            $this->state->forget(SystemState::MAIL_ACCEPTED_AT);
        }
        if ($error !== null) {
            $this->flash($this->t('system.test_mail_failed', ['error' => $error]), 'error');
        } elseif ($this->transport instanceof LogTransport) {
            $this->flash($this->t('system.test_mail_logged'));
        } else {
            $this->flash($this->t('system.test_mail_sent', ['address' => $user->email]));
        }
        return $this->redirect($this->url('admin.system', [], [], 'mail'));
    }

    private function authorizeFull(Visitor $visitor): void
    {
        if (!$visitor->isFullAdministrator()) {
            throw new ForbiddenException($this->t('system.full_admins'));
        }
    }

    /** At most $limit times in ten minutes, per administrator. */
    private function throttle(string $bucket, int $limit): void
    {
        $wait = $this->limiter->hit($bucket, $limit, Duration::fromMinutes(10));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('system.too_often', ['minutes' => max(1, (int) ceil($wait->seconds / 60))]));
        }
    }

    private function backToTasks(): Response
    {
        return $this->redirect($this->url('admin.system', [], [], 'tasks'));
    }
}
