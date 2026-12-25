<?php

declare(strict_types=1);

namespace Inferno\Moderation;

use Inferno\Support\Value;

/**
 * A moderation macro: several steps run together on a thread, offered in
 * some forums or in all of them.
 */
final readonly class Macro
{
    /**
     * @param list<int> $nodeIds the forums it is offered in; empty for all of them
     */
    public function __construct(
        public int $id,
        public string $title,
        public string $description,
        public array $nodeIds,
        public MacroSteps $steps,
        public int $displayOrder,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            title: (string) $row['title'],
            description: (string) $row['description'],
            nodeIds: Value::ints(json_decode((string) ($row['node_ids'] ?? ''), true)),
            steps: MacroSteps::fromJson((string) $row['steps']),
            displayOrder: (int) $row['display_order'],
        );
    }

    public function isOfferedIn(int $nodeId): bool
    {
        return $this->nodeIds === [] || in_array($nodeId, $this->nodeIds, true);
    }
}
