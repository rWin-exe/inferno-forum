<?php

declare(strict_types=1);

namespace Inferno\Statistics;

/** How far back the statistics look, and what one column of a chart stands for. */
enum StatisticsRange: string
{
    /** The last 30 days, by day. */
    case Month = '30d';
    /** The last 13 weeks, by week. */
    case Quarter = '13w';
    /** The last 12 calendar months. */
    case Year = '12m';
    /** Everything, by month or by year. */
    case All = 'all';
}
