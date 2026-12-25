<?php

declare(strict_types=1);

namespace Inferno\System;

use Inferno\Admin\Maintenance;
use Inferno\Alert\AlertService;
use Inferno\Attachment\AttachmentService;
use Inferno\Auth\RememberTokens;
use Inferno\Auth\SignInAlerts;
use Inferno\Cache\Cache;
use Inferno\Cache\GuestPageCache;
use Inferno\Contact\ContactService;
use Inferno\Conversation\ConversationService;
use Inferno\Database\Connection;
use Inferno\Discovery\IndexNow;
use Inferno\EarlyPost\EarlyPosts;
use Inferno\Event\CronRunning;
use Inferno\Event\EventDispatcher;
use Inferno\Forum\DraftService;
use Inferno\Forum\ExpertService;
use Inferno\Forum\ReadTracker;
use Inferno\Forum\RevisionService;
use Inferno\Forum\ScheduledThreads;
use Inferno\Forum\TagService;
use Inferno\Group\GroupMembership;
use Inferno\Invitation\Invitations;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Container;
use Inferno\Kernel\Paths;
use Inferno\Link\LinkPreviews;
use Inferno\Mail\BounceCollector;
use Inferno\Mail\MailLog;
use Inferno\Media\ImageProxyCache;
use Inferno\Moderation\RegistrationBlocks;
use Inferno\Moderation\ReplyBans;
use Inferno\Moderation\StaffAlerts;
use Inferno\Moderation\ThreadSchedules;
use Inferno\Notification\DigestService;
use Inferno\Notification\MissedMail;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\IpRetention;
use Inferno\Queue\JobQueue;
use Inferno\Queue\JobRunner;
use Inferno\Security\RateLimiter;
use Inferno\Session\SessionStore;
use Inferno\Statistics\DailyStatistics;
use Inferno\Storage\FileRemover;
use Inferno\Support\Logger;
use Inferno\Support\Value;
use Inferno\Trophy\PromotionService;
use Inferno\Trophy\TrophyService;
use Inferno\Warning\WarningService;
use Inferno\Webhook\Webhooks;
use Throwable;
use Time\Duration;

/**
 * The periodic maintenance tasks: what `bin/inferno cron` runs, or a hosting
 * provider's scheduler through an address, or visits where there is neither
 * (see RunBy), and what a full administrator can start by hand on the system
 * page.
 *
 * Each task runs on its own: one that fails is logged and reported, and the
 * others still run. One run at a time, also across several servers that
 * share the database: a run holds a lock file in storage/ and the "cron"
 * lease, and a second run (cron while a run started in the browser is busy,
 * cron on another server, or the other way round) does nothing and says so.
 * A run that dies frees the lease after LEASE_SECONDS.
 *
 * How each task went the last time it ran is kept for the system page, with
 * the error of one that failed; a task whose last run failed counts as a
 * warning in the system status (and so on the dashboard) until it runs
 * without one.
 *
 * @phpstan-type TaskResult array{count: int, ms: int, failed: bool, error: string}
 * @phpstan-type TaskReport array{count: int, ms: int, failed: bool, error: string, at: int, by: RunBy}
 */
final class BackgroundTasks
{
    /** The tasks in the order they run, with an English name for the console. */
    public const array TASKS = [
        'digests' => 'Notification summaries',
        'missed_mail' => 'E-mails about what members missed',
        // Before the queued jobs, so the summaries go out in the same run.
        'staff_alerts' => 'Staff e-mail summaries',
        'jobs' => 'Queued jobs',
        'thread_schedules' => 'Scheduled thread changes',
        'scheduled_threads' => 'Scheduled threads',
        'failed_jobs' => 'Old failed jobs',
        'returned_mail' => 'E-mails that came back',
        'sessions' => 'Expired sessions',
        'remember_tokens' => 'Expired remember tokens',
        'rate_limits' => 'Expired rate limits',
        'alerts' => 'Old alerts',
        'read_markers' => 'Stale read markers',
        // Before the uploads: those of a deleted text go in the same run.
        'early_posts' => 'Unclaimed texts of guests',
        'link_previews' => 'Previews of links nobody has seen for long',
        'uploads' => 'Orphaned uploads',
        // After the orphans, whose files may not have gone at once.
        'conversations' => 'Conversations everyone has left',
        'file_deletions' => 'Files waiting to be removed from storage',
        'online' => 'Stale online activity',
        'tokens' => 'Expired tokens',
        'warnings' => 'Expired warnings',
        'deleted_accounts' => 'Accounts deleted after the grace period',
        'unconfirmed_accounts' => 'Accounts never confirmed in time',
        'ip_addresses' => 'IP addresses past retention',
        'contact_messages' => 'Closed contact messages past retention',
        'mail_log' => 'E-mail log past retention',
        'bans' => 'Expired bans',
        'reply_bans' => 'Ended reply bans',
        'registration_blocks' => 'Ended registration blocks',
        'group_requests' => 'Old answers to group requests',
        'invitations' => 'Invitations that ended long ago',
        'login_records' => 'Old login records',
        'drafts' => 'Old drafts',
        'statistics' => 'Daily statistics',
        'planner' => 'Query planner statistics',
        'signatures' => 'Outdated signatures',
        'edit_history' => 'Old edit history',
        'tags' => 'Unused tags',
        // Trophies first: promotions can depend on trophy points.
        'trophies' => 'Trophies',
        'promotions' => 'Promotions',
        'experts' => 'Community experts',
        'webhook_deliveries' => 'Old webhook deliveries',
        'guest_pages' => 'Expired guest pages',
        'indexnow' => 'Changed public threads for search engines',
        'proxied_images' => 'Old proxied images',
        'browsers' => 'Forget browsers unused for 400 days',
        'extensions' => 'Tasks of extensions',
    ];

    /** What each task did the last time it ran (JSON). */
    public const string REPORT = 'cron.tasks';

    /** Longer than any run takes; a run that dies keeps the others waiting this long at most. */
    public const int LEASE_SECONDS = 1800;
    /** How much of an error is kept for the system page; the log has all of it. */
    private const int ERROR_LENGTH = 300;

    public function __construct(
        private readonly SessionStore $sessions,
        private readonly RememberTokens $remember,
        private readonly RateLimiter $limiter,
        private readonly AlertService $alerts,
        private readonly ReadTracker $reads,
        private readonly AttachmentService $attachments,
        private readonly ConversationService $conversations,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Cache $cache,
        private readonly Maintenance $maintenance,
        private readonly RevisionService $revisions,
        private readonly WarningService $warnings,
        private readonly AccountEraser $accounts,
        private readonly IpRetention $ips,
        private readonly JobRunner $jobs,
        private readonly JobQueue $queue,
        private readonly DigestService $digests,
        private readonly MissedMail $missed,
        private readonly TagService $tags,
        private readonly TrophyService $trophies,
        private readonly PromotionService $promotions,
        private readonly Webhooks $webhooks,
        private readonly SystemState $system,
        private readonly GuestPageCache $guestPages,
        private readonly ImageProxyCache $images,
        private readonly SignInAlerts $signIns,
        private readonly ReplyBans $replyBans,
        private readonly ThreadSchedules $schedules,
        private readonly EventDispatcher $events,
        private readonly Container $container,
        private readonly Paths $paths,
        private readonly Logger $logger,
        private readonly StaffAlerts $staffAlerts,
        private readonly ExpertService $experts,
        private readonly IndexNow $indexNow,
        private readonly ScheduledThreads $scheduledThreads,
        private readonly FileRemover $remover,
        private readonly RegistrationBlocks $registrationBlocks,
        private readonly GroupMembership $groupMembership,
        private readonly Invitations $invitations,
        private readonly EarlyPosts $earlyPosts,
        private readonly LinkPreviews $linkPreviews,
        private readonly ContactService $contact,
        private readonly Leases $leases,
        private readonly BounceCollector $returnedMail,
        private readonly MailLog $mailLog,
        private readonly DailyStatistics $dailyStatistics,
    ) {
    }

    /**
     * Runs every task, or the one named, and records how each went.
     *
     * @param string|null $only a key of TASKS; every task when null
     * @param RunBy $by who started it, which decides how long it may take
     *        and what it counts as: only a regular run is cron's
     * @param (callable(string $label, int $count, ?string $error): void)|null $progress
     *        told about each task as it finishes (each task of an extension on its own)
     * @return array<string, TaskResult>|null what each task did; null when another run is busy
     */
    public function run(?string $only = null, RunBy $by = RunBy::Cron, ?callable $progress = null): ?array
    {
        if ($only !== null && !isset(self::TASKS[$only])) {
            throw new \InvalidArgumentException("There is no background task \"{$only}\".");
        }
        $path = $this->paths->storage('cron.lock');
        // Read-only is enough for a lock; without any handle (storage not readable) runs are not kept apart.
        $lock = @fopen($path, 'c') ?: @fopen($path, 'r');
        if ($lock !== false && !flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }
        try {
            $lease = $this->leases->acquire('cron', self::LEASE_SECONDS);
            if ($lease === null) {
                return null;
            }
            try {
                return $this->runUnlocked($only, $by, $progress ?? static function (): void {
                });
            } finally {
                $this->leases->release('cron', $lease);
            }
        } finally {
            if ($lock !== false) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * How each task went the last time it ran, by key; tasks that have not
     * run since this was first recorded are missing.
     *
     * @return array<string, TaskReport>
     */
    public function report(): array
    {
        $stored = json_decode($this->system->get(self::REPORT) ?? '', true);
        if (!is_array($stored)) {
            return [];
        }
        $report = [];
        foreach ($stored as $key => $entry) {
            if (is_string($key) && isset(self::TASKS[$key]) && is_array($entry)) {
                $report[$key] = [
                    'count' => Value::int($entry['count'] ?? null),
                    'ms' => Value::int($entry['ms'] ?? null),
                    'failed' => (bool) ($entry['failed'] ?? false),
                    'error' => Value::string($entry['error'] ?? null),
                    'at' => Value::int($entry['at'] ?? null),
                    'by' => RunBy::tryFrom(Value::string($entry['by'] ?? null)) ?? RunBy::Cron,
                ];
            }
        }
        return $report;
    }

    /**
     * The tasks whose last run failed, by key.
     *
     * @return list<string>
     */
    public function failing(): array
    {
        return array_keys(array_filter($this->report(), static fn (array $task): bool => $task['failed']));
    }

    /**
     * @param callable(string, int, ?string): void $progress
     * @return array<string, TaskResult>
     */
    private function runUnlocked(?string $only, RunBy $by, callable $progress): array
    {
        $now = $this->clock->timestamp();
        $started = hrtime(true);
        $results = [];
        $seconds = $by->seconds();
        foreach ($only !== null ? [$only] : ($seconds === null ? array_keys(self::TASKS) : $this->longestWaiting()) as $key) {
            $taskStarted = hrtime(true);
            if ($seconds !== null && $taskStarted - $started > $seconds * 1e9) {
                break;
            }
            if ($key === 'extensions') {
                [$count, $error] = $this->runExtensionTasks($progress);
            } else {
                try {
                    $count = $this->task($key, $now, $by);
                    $error = null;
                    $progress(self::TASKS[$key], $count, null);
                } catch (Throwable $e) {
                    [$count, $error] = [0, $e->getMessage()];
                    $this->logger->error("The background task \"" . self::TASKS[$key] . "\" failed: {$e->getMessage()}", ['exception' => $e]);
                    $progress(self::TASKS[$key], 0, $e->getMessage());
                }
            }
            $results[$key] = [
                'count' => $count,
                'ms' => intdiv(hrtime(true) - $taskStarted, 1_000_000),
                'failed' => $error !== null,
                'error' => $error === null ? '' : self::brief($error),
            ];
        }
        $this->record($results, $by);
        if ($only === null && $by->isRegular()) {
            // For the system status: whether cron itself runs.
            $this->system->set(SystemState::CRON_FINISHED_AT, (string) $this->clock->timestamp());
            $this->system->set(SystemState::CRON_DURATION_MS, (string) intdiv(hrtime(true) - $started, 1_000_000));
        } elseif ($by === RunBy::Visit) {
            $this->system->set(SystemState::VISIT_FINISHED_AT, (string) $this->clock->timestamp());
        }
        return $results;
    }

    /**
     * The tasks for a run that may have to stop before the last one: those
     * that did not get their turn the time before come first.
     *
     * @return list<string>
     */
    private function longestWaiting(): array
    {
        $report = $this->report();
        $keys = array_keys(self::TASKS);
        // Sorting is stable: tasks of the same run keep their order.
        usort($keys, static fn (string $a, string $b): int => ($report[$a]['at'] ?? 0) <=> ($report[$b]['at'] ?? 0));
        return $keys;
    }

    private function task(string $key, int $now, RunBy $by): int
    {
        return match ($key) {
            'digests' => $this->digests->run(),
            'missed_mail' => $this->missed->run(),
            'staff_alerts' => $this->staffAlerts->sendSummaries(),
            'jobs' => $this->jobs->run($by->maxJobs(), $by->jobSeconds()),
            'failed_jobs' => $this->queue->pruneFailed(),
            'returned_mail' => $this->returnedMail->collect($by === RunBy::Hand),
            'sessions' => $this->sessions->collectGarbage(),
            'remember_tokens' => $this->remember->collectGarbage(),
            'rate_limits' => $this->limiter->collectGarbage(),
            'alerts' => $this->alerts->prune(),
            'read_markers' => $this->reads->prune(),
            'early_posts' => $this->earlyPosts->prune(),
            'link_previews' => $this->linkPreviews->prune(),
            'uploads' => $this->attachments->pruneOrphans(),
            'conversations' => $this->conversations->pruneAbandoned(),
            'file_deletions' => $this->remover->retry(),
            'online' => $this->db->execute('DELETE FROM visitor_activity WHERE last_activity_at < ?', [$now - 86400]),
            'tokens' => $this->db->execute('DELETE FROM user_tokens WHERE expires_at < ?', [$now]),
            'warnings' => $this->warnings->expire(),
            'deleted_accounts' => $this->accounts->eraseDue(),
            'unconfirmed_accounts' => $this->accounts->eraseUnconfirmed(),
            'ip_addresses' => $this->ips->prune(),
            'contact_messages' => $this->contact->prune(),
            'mail_log' => $this->mailLog->prune(),
            'bans' => $this->liftExpiredBans($now),
            'reply_bans' => $this->replyBans->purgeExpired(),
            'registration_blocks' => $this->registrationBlocks->prune(),
            'group_requests' => $this->groupMembership->prune(),
            'invitations' => $this->invitations->prune(),
            'thread_schedules' => $this->schedules->runDue(),
            'scheduled_threads' => $this->scheduledThreads->runDue(),
            'login_records' => $this->db->execute('DELETE FROM login_log WHERE created_at < ?', [$now - 90 * 86400]),
            'drafts' => $this->db->execute('DELETE FROM drafts WHERE updated_at < ?', [$now - DraftService::KEEP_DAYS * 86400]),
            'statistics' => $this->dailyStatistics->record(),
            'planner' => $this->refreshPlannerStatistics(),
            'signatures' => $this->maintenance->rerenderSignatures(),
            'edit_history' => $this->revisions->prune(),
            'tags' => $this->tags->pruneUnused(),
            'trophies' => $this->trophies->award(),
            'promotions' => $this->promotions->run(),
            'experts' => $this->experts->refreshDue(),
            'webhook_deliveries' => $this->webhooks->pruneDeliveries(),
            'guest_pages' => $this->guestPages->prune(),
            'indexnow' => $this->indexNow->run(),
            'proxied_images' => $this->images->prune(),
            'browsers' => $this->signIns->forgetUnused(),
            default => throw new \LogicException("No background task \"{$key}\"."),
        };
    }

    /**
     * The tasks extensions add, each on its own.
     *
     * @param callable(string, int, ?string): void $progress
     * @return array{0: int, 1: ?string} items handled, and the first error (named after its task), if any failed
     */
    private function runExtensionTasks(callable $progress): array
    {
        if (!$this->events->hasListeners(CronRunning::class)) {
            return [0, null];
        }
        [$total, $failed] = [0, null];
        foreach ($this->events->dispatch(new CronRunning())->tasks() as ['label' => $label, 'owner' => $owner, 'task' => $task]) {
            $name = $label . ($owner !== '' ? " ({$owner})" : '');
            try {
                $callable = is_array($task) ? [$this->container->get($task[0]), $task[1]] : $task;
                if (!is_callable($callable)) {
                    throw new \LogicException("{$task[0]}::{$task[1]}() cannot be called.");
                }
                $count = Value::int($callable());
                $total += $count;
                $progress($name, $count, null);
            } catch (Throwable $e) {
                $failed ??= "{$name}: {$e->getMessage()}";
                $this->logger->error("The cron task \"{$label}\" of {$owner} failed: {$e->getMessage()}", ['exception' => $e]);
                $progress($name, 0, $e->getMessage());
            }
        }
        return [$total, $failed];
    }

    /** @param array<string, TaskResult> $results */
    private function record(array $results, RunBy $by): void
    {
        $at = $this->clock->timestamp();
        $report = $this->report();
        foreach ($results as $key => $result) {
            $report[$key] = [...$result, 'at' => $at, 'by' => $by];
        }
        $this->system->set(self::REPORT, json_encode($report, JSON_THROW_ON_ERROR));
    }

    /** An error on one line and short enough for the system page. */
    private static function brief(string $error): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $error));
        return mb_strlen($line) > self::ERROR_LENGTH ? mb_substr($line, 0, self::ERROR_LENGTH - 1) . '…' : $line;
    }

    /** At most every six hours. */
    private function refreshPlannerStatistics(): int
    {
        if ($this->cache->get('cron.planner_statistics') !== null) {
            return 0;
        }
        $done = $this->maintenance->lookAtTables();
        $this->cache->set('cron.planner_statistics', $this->clock->timestamp(), Duration::fromHours(6));
        return $done ? 1 : 0;
    }

    private function liftExpiredBans(int $now): int
    {
        $userIds = array_map(intval(...), $this->db->column('SELECT user_id FROM bans WHERE expires_at > 0 AND expires_at < ?', [$now]));
        if ($userIds !== []) {
            $this->db->execute('DELETE FROM bans WHERE user_id IN (?)', [$userIds]);
            $this->db->execute('UPDATE users SET is_banned = 0 WHERE id IN (?)', [$userIds]);
        }
        return count($userIds);
    }
}
