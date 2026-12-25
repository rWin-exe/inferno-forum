<?php

declare(strict_types=1);

namespace Inferno\Queue;

/**
 * A job handler with retries of its own, instead of the queue's: one pause
 * per retry, so the number of pauses plus one is the number of attempts.
 */
interface RetriesOnSchedule
{
    /**
     * @return non-empty-list<int> seconds to wait before each retry
     */
    public function retryDelays(): array;
}
