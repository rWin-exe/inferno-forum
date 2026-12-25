<?php

declare(strict_types=1);

namespace Inferno\Forum;

/**
 * Aggregated counters of a node including all of its viewable descendants.
 */
final readonly class NodeStats
{
    public function __construct(
        public int $threads,
        public int $posts,
        /** The node (self or descendant) holding the most recent post, if any. */
        public ?Node $latest,
    ) {
    }
}
