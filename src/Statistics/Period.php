<?php

declare(strict_types=1);

namespace Inferno\Statistics;

/** Some days in a row, each a number of days since 1970 (UTC), with its name for people. */
final readonly class Period
{
    /**
     * @param int $first the first day
     * @param int $last the last day
     * @param string $label where there is little room, such as "23 Nov"
     * @param string $name in full, such as "23 Nov – 29 Nov 2026"
     * @param bool $isRunning whether it is not over yet
     */
    public function __construct(
        public int $first,
        public int $last,
        public string $label = '',
        public string $name = '',
        public bool $isRunning = false,
    ) {
    }

    /** A day as stats_daily has it: 20261223. */
    public static function date(int $day): int
    {
        return (int) gmdate('Ymd', $day * 86_400);
    }

    public static function day(int $date): int
    {
        return intdiv((int) gmmktime(0, 0, 0, intdiv($date, 100) % 100, $date % 100, intdiv($date, 10_000)), 86_400);
    }
}
