<?php

declare(strict_types=1);

namespace Inferno\Poll;

final readonly class PollOption
{
    public function __construct(
        public int $id,
        public string $label,
        public int $voteCount,
    ) {
    }
}
