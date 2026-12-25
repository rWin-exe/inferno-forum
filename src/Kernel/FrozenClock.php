<?php

declare(strict_types=1);

namespace Inferno\Kernel;

use DateTimeImmutable;
use DateTimeZone;
use Override;
use Time\Duration;

/**
 * Deterministic clock for tests; time only moves when told to.
 */
final class FrozenClock implements Clock
{
    public function __construct(private int $timestamp = 1_767_225_600)
    {
    }

    public function advance(Duration $by): void
    {
        $this->timestamp += $by->negative ? -$by->seconds : $by->seconds;
    }

    public function set(int $timestamp): void
    {
        $this->timestamp = $timestamp;
    }

    #[Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $this->timestamp)->setTimezone(new DateTimeZone('UTC'));
    }

    #[Override]
    public function timestamp(): int
    {
        return $this->timestamp;
    }
}
