<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\Post as ForumPost;
use Inferno\Forum\PostingService;
use Inferno\Forum\PostRepository;
use Inferno\Forum\RevisionService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\User\UserRepository;

/**
 * A post's edit history: every earlier version with what changed, and
 * restoring one (which is itself an edit, so nothing is ever lost).
 */
final class HistoryController extends Controller
{
    public function __construct(
        private readonly PostRepository $posts,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
        private readonly RevisionService $revisions,
        private readonly PostingService $posting,
        private readonly UserRepository $users,
    ) {
    }

    #[Get('/posts/{id:int}/history', name: 'post.history', middleware: [RequireMember::class])]
    public function show(Visitor $visitor, int $id): Response
    {
        [$post, $thread] = $this->load($visitor, $id);
        $node = $this->nodes->find($thread->nodeId);
        $chain = $node === null ? [] : [...$this->nodes->tree()->ancestors($node->id), $node];
        return $this->render('post/history', [
            'post' => $post,
            'thread' => $thread,
            'revisions' => $this->revisions->forPost($post->id),
            'editor' => $post->lastEditUserId === 0 || $post->lastEditUserId === $post->userId
                ? $post->username
                : ($this->users->find($post->lastEditUserId)->username ?? ''),
            'canRestore' => $this->policy->canEditPost($visitor, $post, $thread),
            'crumbs' => [
                ...array_map(fn ($n): array => ['title' => $n->title, 'url' => $this->url('forum', ['id' => $n->id, 'slug' => $n->slug])], $chain),
                ['title' => $thread->title, 'url' => $this->url('thread', ['id' => $thread->id, 'slug' => $thread->slug()])],
            ],
        ]);
    }

    #[Post('/posts/{id:int}/history/{revision:int}/restore', name: 'post.history.restore', middleware: [RequireMember::class])]
    public function restore(Visitor $visitor, int $id, int $revision): Response
    {
        [$post, $thread] = $this->load($visitor, $id);
        $version = $this->revisions->find($revision);
        if ($version === null || $version->postId !== $post->id) {
            $this->notFound();
        }
        if (!$this->policy->canEditPost($visitor, $post, $thread)) {
            throw new ForbiddenException();
        }
        $this->posting->edit($visitor, $post, $thread, $version->message, revision: $version->id);
        $this->flash($this->t('history.restored'));
        return $this->redirectTo('post', ['id' => $post->id]);
    }

    /**
     * @return array{0: ForumPost, 1: Thread}
     */
    private function load(Visitor $visitor, int $id): array
    {
        $post = $this->posts->findWithAuthor($id);
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        if ($post === null || $thread === null || !$this->policy->canViewPost($visitor, $post, $thread)) {
            $this->notFound();
        }
        if (!$this->policy->canViewHistory($visitor, $post, $thread)) {
            throw new ForbiddenException();
        }
        return [$post, $thread];
    }
}
