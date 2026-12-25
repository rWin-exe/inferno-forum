<?php

declare(strict_types=1);

namespace Inferno\Kernel;

use DateTimeImmutable;
use DateTimeZone;
use Override;

final class SystemClock implements Clock
{
    #[Override]
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    #[Override]
    public function timestamp(): int
    {
        return time();
    }
}
