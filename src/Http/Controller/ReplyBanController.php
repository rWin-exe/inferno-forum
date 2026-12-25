<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Moderation\ReplyBans;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Security\RateLimiter;
use Time\Duration;

use function Inferno\View\thread_crumbs;

/**
 * Keeping single members from replying to a thread, for its moderators.
 */
final class ReplyBanController extends Controller
{
    public function __construct(
        private readonly ReplyBans $bans,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
        private readonly RateLimiter $limiter,
    ) {
    }

    #[Get('/threads/{id:int}/reply-bans', name: 'thread.reply_bans', middleware: [RequireMember::class])]
    public function index(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread, $node] = $this->load($visitor, $id);
        return $this->render('thread/reply-bans', [
            'thread' => $thread,
            'crumbs' => thread_crumbs($this->nodes->tree(), $node, $thread),
            'bans' => $this->bans->forThread($thread->id),
            'durations' => ReplyBans::DURATIONS,
            'reasonMax' => ReplyBans::REASON_MAX,
            // "Stop from replying" next to a post fills in its author.
            'member' => mb_substr($request->string('member'), 0, 50),
        ]);
    }

    #[Post('/threads/{id:int}/reply-bans', middleware: [RequireMember::class])]
    public function store(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread] = $this->load($visitor, $id);
        $wait = $this->limiter->hit(RateLimiter::bucket('reply-ban', (string) $visitor->id), 60, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, $this->t('auth.throttled', ['seconds' => $wait->seconds]));
        }
        $member = $this->bans->ban($visitor, $thread, $request->string('username'), $request->int('days'), $request->string('reason'));
        $this->flash($this->t('moderation.reply_ban_added', ['name' => $member->username]));
        return $this->redirectTo('thread.reply_bans', ['id' => $thread->id]);
    }

    #[Post('/threads/{id:int}/reply-bans/{userId:int}/lift', name: 'thread.reply_bans.lift', middleware: [RequireMember::class])]
    public function lift(Visitor $visitor, int $id, int $userId): Response
    {
        [$thread] = $this->load($visitor, $id);
        $lifted = $this->bans->lift($visitor, $thread, $userId);
        $this->flash($this->t($lifted ? 'moderation.reply_ban_lifted' : 'moderation.reply_ban_gone'));
        return $this->redirectTo('thread.reply_bans', ['id' => $thread->id]);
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
        if (!$this->bans->canManage($visitor, $thread)) {
            throw new ForbiddenException();
        }
        return [$thread, $node];
    }
}
