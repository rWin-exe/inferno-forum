<?php

declare(strict_types=1);

namespace Inferno\Api;

use Inferno\Auth\Visitor;
use Inferno\Forum\Articles;
use Inferno\Forum\Fields\ThreadFieldValues;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\Post;
use Inferno\Forum\PostPresenter;
use Inferno\Forum\PostRepository;
use Inferno\Forum\SuggestionService;
use Inferno\Forum\TagService;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Reaction\ReactionRepository;

/**
 * Forums, threads and posts for the API's controllers: found only where the
 * key's member may see them, and shown with everything that belongs to them.
 */
final readonly class ApiContent
{
    public function __construct(
        private NodeRepository $nodes,
        private ThreadRepository $threads,
        private PostRepository $posts,
        private PostPresenter $presenter,
        private ForumPolicy $policy,
        private TagService $tags,
        private Articles $articles,
        private SuggestionService $suggestions,
        private ThreadFieldValues $fields,
        private ReactionRepository $reactions,
    ) {
    }

    /** @throws NotFoundException also where the member may not see it */
    public function node(Visitor $visitor, int $id): Node
    {
        $node = $this->nodes->find($id);
        if ($node === null || !$this->policy->canViewNode($visitor, $node)) {
            throw new NotFoundException();
        }
        return $node;
    }

    /** @throws NotFoundException also where the member may not see it */
    public function thread(Visitor $visitor, int $id): Thread
    {
        $thread = $this->threads->find($id);
        if ($thread === null || !$this->policy->canViewThread($visitor, $thread)) {
            throw new NotFoundException();
        }
        return $thread;
    }

    /**
     * @return array{0: Post, 1: Thread}
     * @throws NotFoundException also where the member may not see it
     */
    public function post(Visitor $visitor, int $id): array
    {
        $post = $this->posts->findWithAuthor($id);
        $thread = $post !== null ? $this->threads->find($post->threadId) : null;
        if ($post === null || $thread === null || !$this->policy->canViewPost($visitor, $post, $thread)) {
            throw new NotFoundException();
        }
        return [$post, $thread];
    }

    /**
     * One thread, with its tags, answers and what its kind adds.
     *
     * @return array<string, mixed>
     */
    public function showThread(Visitor $visitor, Thread $thread): array
    {
        return ApiPresenter::thread(
            $thread,
            $this->tags->forThread($thread->id),
            $thread->isSuggestion() && $this->suggestions->hasVoted($visitor->id, $thread->id),
            $thread->isArticle() ? $this->articles->of([$thread], $visitor->permissions)[$thread->id] ?? null : null,
            $this->fields->of($thread),
        );
    }

    /**
     * Posts, each with the reaction the member gave it.
     *
     * @param list<Post> $posts
     * @return list<array<string, mixed>>
     */
    public function showPosts(Visitor $visitor, array $posts): array
    {
        $own = $this->reactions->forPosts($visitor->id, array_map(static fn (Post $p): int => $p->id, $posts));
        return array_map(static fn (Post $p): array => ApiPresenter::post($p, $own[$p->id] ?? null), $this->presenter->freshen($posts));
    }

    /**
     * One post as it is now.
     *
     * @return array<string, mixed>
     */
    public function showPost(Visitor $visitor, Post $post): array
    {
        return $this->showPosts($visitor, [$this->posts->findWithAuthor($post->id) ?? $post])[0];
    }
}
