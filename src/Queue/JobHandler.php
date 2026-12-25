<?php

declare(strict_types=1);

namespace Inferno\Queue;

/**
 * Does the work of one job type. Throwing means "try again later"; after
 * the last attempt the job is kept as failed for an administrator to see.
 */
interface JobHandler
{
    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload): void;
}
