<?php

declare(strict_types=1);

namespace Inferno\Moderation;

/**
 * How much waits for approval, by forum and by kind (see ApprovalQueue).
 */
final readonly class ApprovalCounts
{
    /**
     * @param list<array{node: int, thread: bool, reported: bool, count: int, oldest: int}> $groups
     */
    public function __construct(private array $groups)
    {
    }

    /** What a filter of the queue shows, in one forum or (0) in all of them. */
    public function total(string $filter = ApprovalQueue::ALL, int $nodeId = 0): int
    {
        $total = 0;
        foreach ($this->groups as $group) {
            if (($nodeId === 0 || $group['node'] === $nodeId) && self::matches($group, $filter)) {
                $total += $group['count'];
            }
        }
        return $total;
    }

    /**
     * The forums in which something waits.
     *
     * @return array<int, int> forum id => how much
     */
    public function byForum(): array
    {
        $forums = [];
        foreach ($this->groups as $group) {
            $forums[$group['node']] = ($forums[$group['node']] ?? 0) + $group['count'];
        }
        return $forums;
    }

    /** Since when the entry waits that has waited longest; 0 when nothing does. */
    public function oldest(): int
    {
        return $this->groups === [] ? 0 : min(array_column($this->groups, 'oldest'));
    }

    /**
     * @param array{node: int, thread: bool, reported: bool, count: int, oldest: int} $group
     */
    private static function matches(array $group, string $filter): bool
    {
        return match ($filter) {
            ApprovalQueue::THREADS => $group['thread'],
            ApprovalQueue::REPLIES => !$group['thread'],
            ApprovalQueue::REPORTED => $group['reported'],
            default => true,
        };
    }
}
