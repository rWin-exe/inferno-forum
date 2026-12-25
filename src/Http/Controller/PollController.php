<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Moderation\ModerationLog;
use Inferno\Permission\Permission;
use Inferno\Poll\Poll;
use Inferno\Poll\PollForm;
use Inferno\Poll\PollOption;
use Inferno\Poll\PollService;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Support\Value;
use Inferno\View\Engine;

/**
 * Voting in polls, and adding, editing, closing and deleting them. Every
 * action is a plain form post; the script swaps in the returned poll HTML.
 */
#[RouteGroup(prefix: '/threads/{id:int}/poll', name: 'poll.', middleware: [RequireMember::class])]
final class PollController extends Controller
{
    public function __construct(
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
        private readonly PollService $polls,
        private readonly ModerationLog $log,
        private readonly Engine $view,
    ) {
    }

    #[Post('/vote', name: 'vote')]
    public function vote(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread, $poll] = $this->loadPoll($visitor, $id);
        if (!$this->policy->canVoteInPoll($visitor, $thread, $poll)) {
            throw new ForbiddenException();
        }
        $choices = $request->body['choice'] ?? [];
        $this->polls->vote($poll, $visitor->id, Value::ints(is_array($choices) ? $choices : [$choices]));
        return $this->respond($request, $visitor, $thread, 'polls.voted');
    }

    #[Post('/withdraw', name: 'withdraw')]
    public function withdraw(Request $request, Visitor $visitor, int $id): Response
    {
        [$thread, $poll] = $this->loadPoll($visitor, $id);
        if (!$poll->changeVote || !$this->policy->canVoteInPoll($visitor, $thread, $poll)) {
            throw new ForbiddenException();
        }
        $this->polls->withdraw($poll, $visitor->id);
        return $this->respond($request, $visitor, $thread, 'polls.vote_withdrawn');
    }

    #[Get('/create', name: 'create')]
    public function createForm(Visitor $visitor, int $id): Response
    {
        $thread = $this->manageableThread($visitor, $id);
        if ($thread->hasPoll || !$visitor->can(Permission::CreatePoll, $thread->nodeId)) {
            throw new ForbiddenException();
        }
        return $this->render('thread/poll-form', ['thread' => $thread, 'poll' => null, 'crumbs' => $this->crumbs($thread)]);
    }

    #[Post('/create')]
    public function create(Request $request, Visitor $visitor, int $id): Response
    {
        $thread = $this->manageableThread($visitor, $id);
        if ($thread->hasPoll || !$visitor->can(Permission::CreatePoll, $thread->nodeId)) {
            throw new ForbiddenException();
        }
        $input = PollForm::read($request->body);
        \assert($input !== null);
        $this->polls->create($thread->id, $input);
        $this->logIfModerator($visitor, $thread, 'poll_create');
        $this->flash($this->t('polls.created'));
        return $this->redirect($this->threadUrl($thread) . '#poll');
    }

    #[Get('/edit', name: 'edit')]
    public function editForm(Visitor $visitor, int $id): Response
    {
        $thread = $this->manageableThread($visitor, $id);
        $poll = $this->polls->find($thread->id) ?? $this->notFound();
        return $this->render('thread/poll-form', ['thread' => $thread, 'poll' => $poll, 'crumbs' => $this->crumbs($thread)]);
    }

    #[Post('/edit')]
    public function update(Request $request, Visitor $visitor, int $id): Response
    {
        $thread = $this->manageableThread($visitor, $id);
        $poll = $this->polls->find($thread->id) ?? $this->notFound();
        $input = PollForm::read($request->body, editing: true, currentOptionIds: array_map(static fn (PollOption $o): int => $o->id, $poll->options));
        \assert($input !== null);
        $this->polls->update($poll, $input);
        $this->logIfModerator($visitor, $thread, 'poll_edit');
        $this->flash($this->t('common.saved'));
        return $this->redirect($this->threadUrl($thread) . '#poll');
    }

    #[Post('/close', name: 'close')]
    public function close(Request $request, Visitor $visitor, int $id): Response
    {
        $thread = $this->manageableThread($visitor, $id);
        $poll = $this->polls->find($thread->id) ?? $this->notFound();
        $close = $request->bool('close');
        $this->polls->setClosed($poll, $close);
        $this->logIfModerator($visitor, $thread, $close ? 'poll_close' : 'poll_reopen');
        return $this->respond($request, $visitor, $thread, $close ? 'polls.closed_now' : 'polls.reopened');
    }

    #[Post('/delete', name: 'delete')]
    public function delete(Visitor $visitor, int $id): Response
    {
        $thread = $this->manageableThread($visitor, $id);
        $this->polls->find($thread->id) ?? $this->notFound();
        $this->polls->delete($thread->id);
        $this->logIfModerator($visitor, $thread, 'poll_delete');
        $this->flash($this->t('polls.deleted'));
        return $this->redirect($this->threadUrl($thread));
    }

    /**
     * The poll block for scripts, or back to the thread for plain forms.
     */
    private function respond(Request $request, Visitor $visitor, Thread $thread, string $message): Response
    {
        if ($request->wantsJson()) {
            $fresh = $this->threads->find($thread->id) ?? $thread;
            return $this->json([
                'message' => $this->t($message),
                'html' => $this->view->render('thread/_poll', ['pollView' => $this->polls->view($visitor, $fresh), 'thread' => $fresh]),
            ]);
        }
        $this->flash($this->t($message));
        return $this->redirect($this->threadUrl($thread) . '#poll');
    }

    /**
     * @return array{0: Thread, 1: Poll}
     */
    private function loadPoll(Visitor $visitor, int $id): array
    {
        $thread = $this->viewableThread($visitor, $id);
        $poll = $thread->hasPoll ? $this->polls->find($thread->id) : null;
        if ($poll === null) {
            $this->notFound();
        }
        return [$thread, $poll];
    }

    private function manageableThread(Visitor $visitor, int $id): Thread
    {
        $thread = $this->viewableThread($visitor, $id);
        if (!$this->policy->canManagePoll($visitor, $thread)) {
            throw new ForbiddenException();
        }
        return $thread;
    }

    private function viewableThread(Visitor $visitor, int $id): Thread
    {
        $thread = $this->threads->find($id);
        if ($thread === null || !$this->policy->canViewThread($visitor, $thread)) {
            $this->notFound();
        }
        return $thread;
    }

    private function logIfModerator(Visitor $visitor, Thread $thread, string $action): void
    {
        if ($thread->userId !== $visitor->id) {
            $this->log->record($visitor, $action, 'thread', $thread->id, $thread->title, $thread->userId);
        }
    }

    private function threadUrl(Thread $thread): string
    {
        return $this->url('thread', ['id' => $thread->id, 'slug' => $thread->slug()]);
    }

    /**
     * @return list<array{title: string, url: string}>
     */
    private function crumbs(Thread $thread): array
    {
        $node = $this->nodes->find($thread->nodeId);
        $chain = $node === null ? [] : [...$this->nodes->tree()->ancestors($node->id), $node];
        return [
            ...array_map(fn ($n): array => ['title' => $n->title, 'url' => $this->url('forum', ['id' => $n->id, 'slug' => $n->slug])], $chain),
            ['title' => $thread->title, 'url' => $this->threadUrl($thread)],
        ];
    }
}
