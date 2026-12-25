<?php

declare(strict_types=1);

namespace Inferno\Support;

/** More time for work that takes longer than a page. */
final class TimeLimit
{
    /** Hosting packages may switch the function off; the work then has what the server gives it. */
    public static function extend(int $seconds): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit($seconds);
        }
    }
}
