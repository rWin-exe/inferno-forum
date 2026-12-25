<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\ThreadPosters;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Controller;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;

/**
 * "Who posted?" for a thread: everyone who may read the thread may see who
 * wrote in it. Only visible messages count.
 */
final class ThreadPostersController extends Controller
{
    public function __construct(
        private readonly ThreadPosters $posters,
        private readonly ThreadRepository $threads,
        private readonly NodeRepository $nodes,
        private readonly ForumPolicy $policy,
    ) {
    }

    #[Get('/threads/{id:int}/posters', name: 'thread.posters')]
    public function index(Visitor $visitor, int $id): Response
    {
        $thread = $this->threads->find($id);
        $node = $thread !== null ? $this->nodes->find($thread->nodeId) : null;
        if ($thread === null || $node === null || !$this->policy->canViewThread($visitor, $thread)) {
            $this->notFound();
        }
        $chain = [...$this->nodes->tree()->ancestors($node->id), $node];
        return $this->render('thread/posters', [
            'thread' => $thread,
            'crumbs' => [
                ...array_map(fn (Node $n): array => ['title' => $n->title, 'url' => $this->url('forum', ['id' => $n->id, 'slug' => $n->slug])], $chain),
                ['title' => $thread->title, 'url' => $this->url('thread', ['id' => $thread->id, 'slug' => $thread->slug()])],
            ],
            ...$this->posters->forThread($thread->id),
        ]);
    }
}
