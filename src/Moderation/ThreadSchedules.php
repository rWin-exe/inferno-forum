<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Auth\ActingMember;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\ValidationException;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Support\LocalTime;
use Inferno\Support\Logger;
use Inferno\View\Runtime;
use Throwable;

/**
 * Thread changes planned for later: "lock the sign-up thread on Friday at
 * 18:00". The background tasks carry them out, and a thread catches up on
 * its own when someone opens it. Each change is made as the moderator who
 * planned it, with the rights they have when it is due: a moderator who
 * lost them no longer changes anything.
 */
final readonly class ThreadSchedules
{
    public const array ACTIONS = ['lock', 'unlock', 'stick', 'unstick', 'sink', 'unsink', 'move'];

    /** Changes a thread can have planned at once. */
    public const int PER_THREAD = 10;

    public const int MAX_DAYS = 365;

    /** The soonest a change can be planned for, in seconds from now. */
    public const int MIN_LEAD = 60;

    private const string SELECT = 'SELECT s.*, n.title AS target_title,
            u.id AS creator_id, u.username AS creator_username, u.avatar_version AS creator_avatar_version, g.style AS creator_style
        FROM thread_schedules s
        LEFT JOIN nodes n ON n.id = s.target_node_id
        LEFT JOIN users u ON u.id = s.created_by_user_id
        LEFT JOIN user_groups g ON g.id = u.primary_group_id';

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private ThreadRepository $threads,
        private NodeRepository $nodes,
        private ModerationService $moderation,
        private ModerationLog $log,
        private ActingMember $acting,
        private Logger $logger,
        private ContentTranslations $translations,
    ) {
    }

    /**
     * The changes the visitor may plan for a thread: those they may make now.
     *
     * @return list<string>
     */
    public function actionsFor(Visitor $visitor, Thread $thread): array
    {
        if ($visitor->isGuest) {
            return [];
        }
        return array_values(array_filter(self::ACTIONS, static fn (string $action): bool => $visitor->can(self::permission($action), $thread->nodeId)));
    }

    public function canManage(Visitor $visitor, Thread $thread): bool
    {
        return $this->actionsFor($visitor, $thread) !== [];
    }

    /**
     * The changes planned for a thread, soonest first, including any that
     * are due and not carried out yet.
     *
     * @return list<ThreadSchedule>
     */
    public function forThread(int $threadId): array
    {
        // Few threads have any: the names that go with them are looked up only then.
        if ($this->db->scalar('SELECT 1 FROM thread_schedules WHERE thread_id = ? LIMIT 1', [$threadId]) === null) {
            return [];
        }
        return array_map($this->schedule(...), $this->db->select(self::SELECT . ' WHERE s.thread_id = ? ORDER BY s.run_at, s.id', [$threadId]));
    }

    /**
     * Carries out the due changes among a thread's, so that whoever opens the
     * thread sees it as planned; true when the thread changed.
     *
     * @param list<ThreadSchedule> $schedules
     */
    public function catchUp(array $schedules): bool
    {
        $now = $this->clock->timestamp();
        $changed = false;
        foreach ($schedules as $schedule) {
            if ($schedule->runAt <= $now && $this->claim($schedule->id)) {
                $changed = $this->carryOut($schedule) || $changed;
            }
        }
        return $changed;
    }

    /**
     * The next lock or unlock that would change the thread, for its readers.
     *
     * @param list<ThreadSchedule> $schedules
     */
    public function nextLockChange(Thread $thread, array $schedules): ?ThreadSchedule
    {
        $now = $this->clock->timestamp();
        $action = $thread->isLocked ? 'unlock' : 'lock';
        return array_find($schedules, static fn (ThreadSchedule $s): bool => $s->action === $action && $s->runAt > $now);
    }

    /**
     * Plans a change. $when is a date and time as a browser's date and time
     * field sends it, in the visitor's time zone.
     */
    public function add(Visitor $visitor, Thread $thread, string $action, string $when, int $targetNodeId = 0): int
    {
        $allowed = $this->actionsFor($visitor, $thread);
        if ($allowed === []) {
            throw new ForbiddenException();
        }
        $translator = Runtime::translator();
        $now = $this->clock->timestamp();
        $runAt = LocalTime::parse($when);
        $target = $action === 'move' ? $this->nodes->find($targetNodeId) : null;

        $errors = [];
        if (!in_array($action, $allowed, true)) {
            $errors['action'] = $translator->get('moderation.schedule_error_action');
        } elseif ((int) $this->db->scalar('SELECT COUNT(*) FROM thread_schedules WHERE thread_id = ?', [$thread->id]) >= self::PER_THREAD) {
            $errors['action'] = $translator->get('moderation.schedule_error_full', ['max' => self::PER_THREAD]);
        }
        $errors['run_at'] = match (true) {
            $runAt === null => $translator->get('moderation.schedule_error_time'),
            $runAt < $now + self::MIN_LEAD => $translator->get('moderation.schedule_error_soon'),
            $runAt > $now + self::MAX_DAYS * 86_400 => $translator->get('moderation.schedule_error_far', ['days' => self::MAX_DAYS]),
            default => null,
        };
        if ($action === 'move' && ($target === null || $target->type !== NodeType::Forum || $target->id === $thread->nodeId
            || !$visitor->can(Permission::ModMoveThreads, $target->id) || !$visitor->can(Permission::ViewNode, $target->id))) {
            $errors['node_id'] = $translator->get('moderation.error_forum');
        }
        $errors = array_filter($errors, static fn (?string $error): bool => $error !== null);
        if ($errors !== [] || $runAt === null) {
            throw new ValidationException($errors, ['action' => $action, 'run_at' => $when, 'node_id' => (string) $targetNodeId]);
        }

        return $this->db->transaction(function (Connection $db) use ($visitor, $thread, $action, $runAt, $target, $now): int {
            $id = $db->insert('thread_schedules', [
                'thread_id' => $thread->id,
                'action' => $action,
                'target_node_id' => $target->id ?? 0,
                'run_at' => $runAt,
                'created_by_user_id' => $visitor->id,
                'created_at' => $now,
            ]);
            $this->log->record($visitor, 'thread_schedule', 'thread', $thread->id, $thread->title, $thread->userId, self::details(
                $action,
                $runAt,
                $target === null ? null : $this->translations->stored(Translatable::Forum, $target->id, 'title', $target->title),
            ));
            return $id;
        });
    }

    /** Drops a planned change; false when it was carried out or dropped already. */
    public function cancel(Visitor $visitor, Thread $thread, int $id): bool
    {
        $schedule = array_find($this->forThread($thread->id), static fn (ThreadSchedule $s): bool => $s->id === $id);
        if ($schedule === null) {
            return false;
        }
        if (!in_array($schedule->action, $this->actionsFor($visitor, $thread), true)) {
            throw new ForbiddenException();
        }
        if (!$this->claim($schedule->id)) {
            return false;
        }
        $this->log->record($visitor, 'thread_unschedule', 'thread', $thread->id, $thread->title, $thread->userId, self::details(
            $schedule->action,
            $schedule->runAt,
            $schedule->action === 'move' ? $this->translations->stored(Translatable::Forum, $schedule->targetNodeId, 'title', $schedule->targetTitle) : null,
        ));
        return true;
    }

    /** Carries out the changes that are due, oldest first; returns how many changed a thread. */
    public function runDue(int $limit = 200): int
    {
        $rows = $this->db->select(self::SELECT . ' WHERE s.run_at <= ? ORDER BY s.run_at, s.id LIMIT ' . max(1, $limit), [$this->clock->timestamp()]);
        $done = 0;
        foreach (array_map($this->schedule(...), $rows) as $schedule) {
            if ($this->claim($schedule->id) && $this->carryOut($schedule)) {
                $done++;
            }
        }
        return $done;
    }

    /** Whoever removes a planned change carries it out: two runners never both do. */
    private function claim(int $id): bool
    {
        return $this->db->execute('DELETE FROM thread_schedules WHERE id = ?', [$id]) === 1;
    }

    /** Makes the change as its moderator; false when nothing changed. */
    private function carryOut(ThreadSchedule $schedule): bool
    {
        $thread = $this->threads->find($schedule->threadId);
        if ($thread === null) {
            return false;
        }
        $visitor = $this->acting->visitor($schedule->creator->id ?? 0);
        if ($visitor === null) {
            $this->logger->info('A planned thread change was skipped: the account that planned it can no longer act.', ['thread' => $thread->id, 'action' => $schedule->action]);
            return false;
        }
        try {
            switch ($schedule->action) {
                case 'lock':
                case 'unlock':
                    if ($thread->isLocked === ($schedule->action === 'lock')) {
                        return false;
                    }
                    $this->moderation->setLocked($visitor, $thread, $schedule->action === 'lock', scheduled: true);
                    return true;
                case 'stick':
                case 'unstick':
                    if ($thread->isSticky === ($schedule->action === 'stick')) {
                        return false;
                    }
                    $this->moderation->setSticky($visitor, $thread, $schedule->action === 'stick', scheduled: true);
                    return true;
                case 'sink':
                case 'unsink':
                    if ($thread->isSunk === ($schedule->action === 'sink')) {
                        return false;
                    }
                    $this->moderation->setSunk($visitor, $thread, $schedule->action === 'sink', scheduled: true);
                    return true;
                case 'move':
                    $target = $this->nodes->find($schedule->targetNodeId);
                    if ($target === null || $target->id === $thread->nodeId) {
                        return false;
                    }
                    $this->moderation->move($visitor, $thread, $target, scheduled: true);
                    return true;
            }
        } catch (ForbiddenException) {
            $this->logger->info('A planned thread change was skipped: its moderator may no longer make it.', ['thread' => $thread->id, 'action' => $schedule->action, 'user' => $visitor->id]);
        } catch (Throwable $e) {
            $this->logger->error("A planned thread change failed: {$e->getMessage()}", ['exception' => $e, 'thread' => $thread->id]);
        }
        return false;
    }

    private static function permission(string $action): Permission
    {
        return match ($action) {
            'lock', 'unlock' => Permission::ModLockThreads,
            'stick', 'unstick' => Permission::ModStickThreads,
            'sink', 'unsink' => Permission::ModSinkThreads,
            default => Permission::ModMoveThreads,
        };
    }

    /**
     * @return array<string, string>
     */
    private static function details(string $action, int $runAt, ?string $forum): array
    {
        return ['action' => $action, 'run_at' => gmdate('Y-m-d H:i', $runAt) . ' UTC', ...($forum !== null ? ['forum' => $forum] : [])];
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function schedule(array $row): ThreadSchedule
    {
        return ThreadSchedule::fromRow($this->translations->joined($row, 'target_title', Translatable::Forum, 'target_node_id'));
    }
}
