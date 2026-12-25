<?php

declare(strict_types=1);

namespace Inferno\Permission;

use LogicException;

/**
 * Compiled permissions of one group combination: a global bit mask and one
 * bit mask per node. Immutable and cheap to check.
 */
final readonly class PermissionSet
{
    /**
     * @param array<int, int> $nodeMasks node id => mask
     */
    public function __construct(
        public int $globalMask,
        public array $nodeMasks,
    ) {
    }

    public static function none(): self
    {
        return new self(0, []);
    }

    public function has(Permission $permission, ?int $nodeId = null): bool
    {
        if ($permission->scope() === Scope::Global) {
            return ($this->globalMask & $permission->mask()) !== 0;
        }
        if ($nodeId === null) {
            throw new LogicException("Permission {$permission->value} is node-scoped; a node id is required.");
        }
        return (($this->nodeMasks[$nodeId] ?? 0) & $permission->mask()) !== 0;
    }

    /** Whether the permission is granted in at least one node. */
    public function hasInAnyNode(Permission $permission): bool
    {
        $mask = $permission->mask();
        return array_any($this->nodeMasks, static fn (int $nodeMask): bool => ($nodeMask & $mask) !== 0);
    }

    /**
     * @return list<int>
     */
    public function nodesWith(Permission $permission): array
    {
        $mask = $permission->mask();
        return array_keys(array_filter($this->nodeMasks, static fn (int $nodeMask): bool => ($nodeMask & $mask) !== 0));
    }
}
