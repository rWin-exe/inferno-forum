<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Support\Value;

/**
 * The computing time this process has used, in seconds. Tests that some work
 * stays within bounds measure with it: unlike the clock on the wall, it does
 * not run on while the machine is busy with something else.
 */
final class CpuTime
{
    public static function used(): float
    {
        $usage = Value::map(getrusage());
        $seconds = 0.0;
        foreach (['ru_utime', 'ru_stime'] as $kind) {
            $seconds += Value::int($usage["{$kind}.tv_sec"] ?? null) + Value::int($usage["{$kind}.tv_usec"] ?? null) / 1e6;
        }
        return $seconds;
    }
}
