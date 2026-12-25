<?php

declare(strict_types=1);

namespace Inferno\System;

/** Who started a run of the background tasks. */
enum RunBy: string
{
    /** The server's cron, with bin/inferno cron. */
    case Cron = 'cron';
    /** The scheduler of a hosting package, which opens an address (CronAddress). */
    case Address = 'address';
    /** Somebody's visit, on a board where neither of those runs (TasksByVisits). */
    case Visit = 'visit';
    /** An administrator, on the system page. */
    case Hand = 'hand';

    /** Whether it comes back by itself, however few visitors the board has. */
    public function isRegular(): bool
    {
        return $this === self::Cron || $this === self::Address;
    }

    /** Queued jobs it works through at most; a web server gives a request less time than cron has. */
    public function maxJobs(): int
    {
        return $this === self::Cron ? 1000 : 200;
    }

    public function jobSeconds(): float
    {
        return match ($this) {
            self::Cron => 60.0,
            self::Address, self::Hand => 20.0,
            self::Visit => 5.0,
        };
    }

    /**
     * After this long no further task is started, and the next run goes on
     * with those that waited longest; null to run every task each time.
     */
    public function seconds(): ?float
    {
        return $this === self::Visit ? 10.0 : null;
    }
}
