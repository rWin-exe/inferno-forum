<?php

declare(strict_types=1);

namespace Inferno\Search;

use Inferno\Auth\Visitor;
use Inferno\Forum\ForumPolicy;
use Inferno\Forum\Node;
use Inferno\Forum\NodeRepository;
use Inferno\Forum\NodeTree;
use Inferno\Forum\NodeType;
use Inferno\Forum\Thread;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Permission\Permission;
use Inferno\Security\RateLimiter;
use Time\Duration;

/**
 * What a search may cover and how often one may search, the same on the
 * website and in the API: the forums whose threads the visitor may read,
 * optionally narrowed to one of them with its subforums, or to one thread
 * the visitor may read.
 */
final readonly class SearchAccess
{
    public const int MEMBER_SEARCHES_PER_MINUTE = 30;
    public const int GUEST_SEARCHES_PER_MINUTE = 10;

    public function __construct(
        private NodeRepository $nodes,
        private ThreadRepository $threads,
        private ForumPolicy $policy,
        private RateLimiter $limiter,
    ) {
    }

    /** The node tree as the visitor sees it. */
    public function tree(Visitor $visitor): NodeTree
    {
        return $this->nodes->tree()->visibleTo($visitor->permissions);
    }

    /**
     * Forums whose threads the visitor may read, in board order.
     *
     * @return list<array{node: Node, depth: int}>
     */
    public function forums(Visitor $visitor, ?NodeTree $tree = null): array
    {
        return array_values(array_filter(
            ($tree ?? $this->tree($visitor))->flatten(),
            static fn (array $e): bool => $e['node']->type === NodeType::Forum && $visitor->can(Permission::ViewThreads, $e['node']->id)
                && $visitor->can(Permission::ViewOthersThreads, $e['node']->id),
        ));
    }

    /**
     * The forums a search covers. A forum or thread the visitor may not
     * read is ignored, as if none had been given.
     *
     * @return array{nodeIds: list<int>, thread: ?Thread}
     */
    public function scope(Visitor $visitor, int $forumId = 0, int $threadId = 0, ?NodeTree $tree = null): array
    {
        $tree ??= $this->tree($visitor);
        $readable = array_map(static fn (array $e): int => $e['node']->id, $this->forums($visitor, $tree));

        $thread = $threadId > 0 ? $this->threads->find($threadId) : null;
        if ($thread !== null && $this->policy->canViewThread($visitor, $thread) && in_array($thread->nodeId, $readable, true)) {
            return ['nodeIds' => [$thread->nodeId], 'thread' => $thread];
        }
        if ($forumId > 0 && in_array($forumId, $readable, true)) {
            return ['nodeIds' => [$forumId, ...array_values(array_intersect($tree->descendantIds($forumId), $readable))], 'thread' => null];
        }
        return ['nodeIds' => $readable, 'thread' => null];
    }

    /** Counts one search against the visitor's limit. */
    public function throttle(Visitor $visitor, string $ip): void
    {
        $bucket = RateLimiter::bucket('search', $visitor->isGuest ? $ip : (string) $visitor->id);
        $wait = $this->limiter->hit(
            $bucket,
            $visitor->isGuest ? self::GUEST_SEARCHES_PER_MINUTE : self::MEMBER_SEARCHES_PER_MINUTE,
            Duration::fromMinutes(1),
        );
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
    }
}
