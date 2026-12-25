<?php

declare(strict_types=1);

namespace Inferno\Permission;

/**
 * How one permission comes out for a set of groups, board-wide or in one
 * forum: for every group the value it has at each level, from the board
 * down to the forum, and what all groups together give.
 */
final readonly class PermissionTrace
{
    /**
     * @param list<int> $path the forums from the top down to the one asked about; [] board-wide
     * @param array<int, list<array{node: int, own: ?PermissionValue, result: ?PermissionValue}>> $steps group id => one step per level,
     *        the board first (node 0), then each forum of the path
     * @param array<int, ?PermissionValue> $results group id => its value in the end
     * @param int $hiddenBy the forum above (or the forum itself) that the groups may not view, which hides everything below it; 0 when none
     */
    public function __construct(
        public Permission $permission,
        public array $path,
        public array $steps,
        public array $results,
        public bool $allowed,
        public int $hiddenBy,
    ) {
    }

    /** Whether some group holds Never, which no other group's Allow can outweigh. */
    public function neverWins(): bool
    {
        return in_array(PermissionValue::Never, $this->results, true);
    }

    /**
     * The groups that set Never.
     *
     * @return list<int>
     */
    public function neverFrom(): array
    {
        return array_keys(array_filter($this->results, static fn (?PermissionValue $value): bool => $value === PermissionValue::Never));
    }

    /**
     * The groups whose Allow gives the permission.
     *
     * @return list<int>
     */
    public function allowedBy(): array
    {
        return array_keys(array_filter($this->results, static fn (?PermissionValue $value): bool => $value === PermissionValue::Allow));
    }
}
