<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\User\UserSummary;

/**
 * A change planned for a thread: locked, unlocked, pinned, unpinned or
 * moved at a set time.
 */
final readonly class ThreadSchedule
{
    public function __construct(
        public int $id,
        public int $threadId,
        /** lock, unlock, stick, unstick or move */
        public string $action,
        public int $targetNodeId,
        /** The forum a move leads to; empty when it no longer exists. */
        public string $targetTitle,
        public int $runAt,
        /** Null when the account that planned it no longer exists. */
        public ?UserSummary $creator,
        public int $createdAt,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row thread_schedules columns, the target forum's title, the planner as creator_*
     */
    public static function fromRow(array $row): self
    {
        $creator = UserSummary::fromRow($row, 'creator_');
        return new self(
            id: (int) $row['id'],
            threadId: (int) $row['thread_id'],
            action: (string) $row['action'],
            targetNodeId: (int) $row['target_node_id'],
            targetTitle: (string) ($row['target_title'] ?? ''),
            runAt: (int) $row['run_at'],
            creator: $creator->id > 0 && $creator->username !== '' ? $creator : null,
            createdAt: (int) $row['created_at'],
        );
    }
}
