<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Support\Value;

/** A text the team inserts into replies: a moderator's own, or shared with the team. */
final readonly class SavedReply
{
    /**
     * @param list<int> $nodeIds the forums it is offered in; empty for all of them
     */
    public function __construct(
        public int $id,
        public int $userId,
        public bool $isShared,
        public string $title,
        public string $message,
        public array $nodeIds,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            userId: (int) $row['user_id'],
            isShared: (bool) $row['is_shared'],
            title: (string) $row['title'],
            message: (string) $row['message'],
            nodeIds: Value::ints(json_decode((string) ($row['node_ids'] ?? ''), true)),
        );
    }

    public function isOfferedIn(int $nodeId): bool
    {
        return $this->nodeIds === [] || in_array($nodeId, $this->nodeIds, true);
    }
}
