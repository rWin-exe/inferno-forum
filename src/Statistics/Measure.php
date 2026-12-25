<?php

declare(strict_types=1);

namespace Inferno\Statistics;

/** What is counted for each day; the value is the column of stats_daily. */
enum Measure: string
{
    case ActiveMembers = 'active_members';
    case Registrations = 'registrations';
    case Posts = 'posts';
    case Threads = 'threads';
    case Reactions = 'reactions';

    /** Somebody who comes every day is still one member: over several days this is a daily average. */
    public function isAverage(): bool
    {
        return $this === self::ActiveMembers;
    }
}
