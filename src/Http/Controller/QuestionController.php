<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\HelpfulVoteService;
use Inferno\Forum\PostRepository;
use Inferno\Forum\QuestionService;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Post;

/**
 * Marking a reply as the solution of a question thread, or unmarking it,
 * and voting replies helpful.
 */
final class QuestionController extends Controller
{
    public function __construct(
        private readonly PostRepository $posts,
        private readonly ThreadRepository $threads,
        private readonly ForumPolicy $policy,
        private readonly QuestionService $questions,
        private readonly HelpfulVoteService $votes,
    ) {
    }

    #[Post('/posts/{id:int}/solution', name: 'post.solution', middleware: [RequireMember::class])]
    public function solution(Request $request, Visitor $visitor, int $id): Response
    {
        $post = $this->posts->find($id);
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        if ($post === null || $thread === null || !$this->policy->canViewPost($visitor, $post, $thread)) {
            $this->notFound();
        }

        $mark = $request->bool('mark');
        if ($mark) {
            $this->questions->markSolution($visitor, $thread, $post);
        } elseif ($thread->isSolved() && $thread->solutionPostId === $post->id) {
            $this->questions->unmarkSolution($visitor, $thread);
        }
        $message = $this->t($mark ? 'questions.marked' : 'questions.unmarked');
        if ($request->wantsJson()) {
            return $this->json(['solution' => $mark ? $post->id : 0, 'message' => $message]);
        }
        $this->flash($message);
        return $this->redirectTo('post', ['id' => $post->id]);
    }

    #[Post('/posts/{id:int}/helpful', name: 'post.helpful', middleware: [RequireMember::class])]
    public function helpful(Request $request, Visitor $visitor, int $id): Response
    {
        $post = $this->posts->find($id);
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        if ($post === null || $thread === null || !$this->policy->canViewPost($visitor, $post, $thread)) {
            $this->notFound();
        }
        $result = $this->votes->vote($visitor, $post, $thread, $request->bool('helpful'));
        if ($request->wantsJson()) {
            return $this->json($result);
        }
        return $this->redirectTo('post', ['id' => $post->id]);
    }
}
