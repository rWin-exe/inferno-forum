<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeType;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Clock;
use Inferno\Moderation\ThreadSchedules;
use Inferno\Permission\Permission;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\RateLimiter;
use Inferno\Support\LocalTime;
use Inferno\View\Runtime;
use Time\Duration;

use function Inferno\View\thread_crumbs;

/**
 * Planning thread changes for later, for the thread's moderators.
 */
final class ThreadScheduleController extends Controller
{
    public function __construct(
        private readonly ThreadSchedules $schedules,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
        private readonly RateLimiter $limiter,
        private readonly Clock $clock,
    ) {
    }

    #[Get('/threads/{id:int}/schedule', name: 'thread.schedule', middleware: [RequireMember::class])]
    public function index(Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->load($visitor, $id);
        $schedules = $this->schedules->forThread($thread->id);
        if ($this->schedules->catchUp($schedules)) {
            [$thread, $node] = $this->load($visitor, $id);
        }
        $now = $this->clock->timestamp();
        $zone = Runtime::timezone();
        $actions = $this->schedules->actionsFor($visitor, $thread);
        return $this->render('thread/schedule', [
            'thread' => $thread,
            'crumbs' => thread_crumbs($this->nodes->tree(), $node, $thread),
            'schedules' => $this->schedules->forThread($thread->id),
            'actions' => $actions,
            'forums' => in_array('move', $actions, true) ? $this->forums($visitor, $thread) : [],
            'timezone' => $zone->getName(),
            'earliest' => LocalTime::field($now + ThreadSchedules::MIN_LEAD),
            'latest' => LocalTime::field($now + ThreadSchedules::MAX_DAYS * 86_400),
            'perThread' => ThreadSchedules::PER_THREAD,
        ]);
    }

    #[Post('/threads/{id:int}/schedule', middleware: [RequireMember::class])]
    public function store(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread] = $this->load($visitor, $id);
        $wait = $this->limiter->hit(RateLimiter::bucket('thread-schedule', (string) $visitor->id), 60, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => $wait->seconds]));
        }
        $this->schedules->add($visitor, $thread, $request->string('action'), $request->string('run_at'), $request->int('node_id'));
        $this->flash($this->t('moderation.schedule_added'));
        return $this->redirectTo('thread.schedule', ['id' => $thread->id]);
    }

    #[Post('/threads/{id:int}/schedule/{scheduleId:int}/cancel', name: 'thread.schedule.cancel', middleware: [RequireMember::class])]
    public function cancel(Visitor $visitor, int $id, int $scheduleId): Response
    {
        [$thread] = $this->load($visitor, $id);
        $cancelled = $this->schedules->cancel($visitor, $thread, $scheduleId);
        $this->flash($this->t($cancelled ? 'moderation.schedule_cancelled' : 'moderation.schedule_gone'));
        return $this->redirectTo('thread.schedule', ['id' => $thread->id]);
    }

    /**
     * @return array{0: Thread, 1: Node}
     */
    private function load(Visitor $visitor, int $id): array
    {
        $thread = $this->threads->find($id);
        $node = $thread !== null ? $this->nodes->find($thread->nodeId) : null;
        if ($thread === null || $node === null || !$this->policy->canViewThread($visitor, $thread)) {
            $this->notFound();
        }
        if (!$this->schedules->canManage($visitor, $thread)) {
            throw new ForbiddenException();
        }
        return [$thread, $node];
    }

    /**
     * Where the thread can be moved: forums the visitor can see, other than
     * its own; those they may not move threads into are listed but not offered.
     *
     * @return list<array{node: Node, depth: int, allowed: bool}>
     */
    private function forums(Visitor $visitor, Thread $thread): array
    {
        return array_map(
            static fn (array $entry): array => $entry + ['allowed' => $entry['node']->type === NodeType::Forum
                && $visitor->can(Permission::ModMoveThreads, $entry['node']->id) && $visitor->can(Permission::ViewNode, $entry['node']->id)],
            array_values(array_filter(
                $this->nodes->tree()->visibleTo($visitor->permissions)->flatten(),
                static fn (array $entry): bool => $entry['node']->id !== $thread->nodeId && $visitor->can(Permission::ViewNode, $entry['node']->id),
            )),
        );
    }
}
