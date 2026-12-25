<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Permission\Permission;
use Inferno\Permission\PermissionSet;

/**
 * In-memory view of the node hierarchy (boards have tens to a few hundred
 * nodes, so the whole tree is loaded in one query per request).
 */
final class NodeTree
{
    /** @var array<int, list<int>> parent id => child ids, in display order */
    private array $children = [];

    /**
     * @param array<int, Node> $nodes keyed by id
     */
    public function __construct(private readonly array $nodes)
    {
        foreach ($nodes as $node) {
            $this->children[$node->parentId][] = $node->id;
        }
    }

    public function get(int $id): ?Node
    {
        return $this->nodes[$id] ?? null;
    }

    /**
     * @return array<int, Node>
     */
    public function all(): array
    {
        return $this->nodes;
    }

    /**
     * @return list<Node>
     */
    public function children(int $parentId): array
    {
        return array_map(fn (int $id): Node => $this->nodes[$id], $this->children[$parentId] ?? []);
    }

    /**
     * Ancestors from the root down to the direct parent.
     *
     * @return list<Node>
     */
    public function ancestors(int $id): array
    {
        $chain = [];
        $guard = 0;
        $current = $this->nodes[$id] ?? null;
        while ($current !== null && $current->parentId !== 0 && $guard++ < 64) {
            $current = $this->nodes[$current->parentId] ?? null;
            if ($current !== null) {
                array_unshift($chain, $current);
            }
        }
        return $chain;
    }

    /**
     * @return list<int>
     */
    public function descendantIds(int $id): array
    {
        $ids = [];
        $stack = $this->children[$id] ?? [];
        while ($stack !== []) {
            $child = array_pop($stack);
            $ids[] = $child;
            array_push($stack, ...($this->children[$child] ?? []));
        }
        return $ids;
    }

    /**
     * Depth-first list for select inputs and admin listings.
     *
     * @return list<array{node: Node, depth: int}>
     */
    public function flatten(int $parentId = 0, int $depth = 0): array
    {
        $list = [];
        foreach ($this->children($parentId) as $node) {
            $list[] = ['node' => $node, 'depth' => $depth];
            array_push($list, ...$this->flatten($node->id, $depth + 1));
        }
        return $list;
    }

    /** Only nodes the permission set may view (descendants of hidden nodes are hidden too). */
    public function visibleTo(PermissionSet $permissions): self
    {
        return $this->filter(static fn (Node $node): bool => $permissions->has(Permission::ViewNode, $node->id));
    }

    /**
     * Only some of the nodes; what lies below a node left out hangs in the air
     * and shows in none of the lists that start at the top.
     *
     * @param \Closure(Node): bool $keep
     */
    public function filter(\Closure $keep): self
    {
        return new self(array_filter($this->nodes, $keep));
    }

    /**
     * Forums whose threads the permission set may read, all of them: lists
     * across forums leave out those where only one's own threads can be read.
     *
     * @return list<int>
     */
    public function readableForumIds(PermissionSet $permissions): array
    {
        $ids = [];
        foreach ($this->nodes as $node) {
            if ($node->type === NodeType::Forum && $permissions->has(Permission::ViewNode, $node->id) && $permissions->has(Permission::ViewThreads, $node->id)
                && $permissions->has(Permission::ViewOthersThreads, $node->id)) {
                $ids[] = $node->id;
            }
        }
        return $ids;
    }

    /**
     * Threads and messages of a forum with all below it, and the forum with
     * the latest post; with a reader, only among forums whose threads they
     * may read, all of them (the counts include everything).
     */
    public function stats(int $id, ?PermissionSet $reader = null): NodeStats
    {
        $node = $this->nodes[$id] ?? null;
        if ($node === null) {
            return new NodeStats(0, 0, null);
        }
        $threads = $node->threadCount;
        $posts = $node->postCount;
        $latest = null;
        foreach ([$id, ...$this->descendantIds($id)] as $nodeId) {
            $each = $this->nodes[$nodeId];
            if ($nodeId !== $id) {
                $threads += $each->threadCount;
                $posts += $each->postCount;
            }
            $shown = $reader === null || ($reader->has(Permission::ViewThreads, $nodeId) && $reader->has(Permission::ViewOthersThreads, $nodeId));
            if ($shown && $each->lastPostAt > ($latest->lastPostAt ?? 0)) {
                $latest = $each;
            }
        }
        return new NodeStats($threads, $posts, $latest);
    }
}
