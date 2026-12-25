<?php

declare(strict_types=1);

namespace Inferno\Queue;

final readonly class Job
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public int $id,
        public string $type,
        public array $payload,
        /** Including the attempt now running. */
        public int $attempts,
    ) {
    }
}
