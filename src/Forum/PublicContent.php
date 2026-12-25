<?php

declare(strict_types=1);

namespace Inferno\Forum;

use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;

/**
 * What the board shows to anyone: the forums whose threads guests may
 * read. Feeds, the sitemap and search engines see exactly this, whoever
 * asks, so nothing reserved for members can leak through them.
 */
final readonly class PublicContent
{
    public function __construct(
        private PermissionService $permissions,
        private NodeRepository $nodes,
    ) {
    }

    public function isPublic(): bool
    {
        return $this->permissions->forGuests()->has(Permission::ViewBoard);
    }

    /**
     * @return list<Node> forums with threads guests can read, in tree order
     */
    public function forums(): array
    {
        if (!$this->isPublic()) {
            return [];
        }
        $guest = $this->permissions->forGuests();
        $forums = [];
        foreach ($this->nodes->tree()->visibleTo($guest)->flatten() as $entry) {
            $node = $entry['node'];
            if ($node->type === NodeType::Forum && $guest->has(Permission::ViewThreads, $node->id) && $guest->has(Permission::ViewOthersThreads, $node->id)) {
                $forums[] = $node;
            }
        }
        return $forums;
    }

    /**
     * @return list<int>
     */
    public function forumIds(): array
    {
        return array_map(static fn (Node $node): int => $node->id, $this->forums());
    }

    public function isPublicForum(int $nodeId): bool
    {
        return in_array($nodeId, $this->forumIds(), true);
    }
}
