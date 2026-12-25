<?php

declare(strict_types=1);

namespace Inferno\Kernel;

use DateTimeImmutable;

/**
 * Abstraction over the current time so that all time-dependent logic
 * (rate limits, read tracking, edit windows, token expiry) is testable.
 */
interface Clock
{
    public function now(): DateTimeImmutable;

    /** Current Unix timestamp in seconds. */
    public function timestamp(): int;
}
