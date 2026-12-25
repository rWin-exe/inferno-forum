<?php

declare(strict_types=1);

return [
    'title' => 'Statistics',
    'range' => 'Range',
    'range_30d' => '30 days',
    'range_13w' => '13 weeks',
    'range_12m' => '12 months',
    'range_all' => 'Whole time',
    'export' => 'Download as CSV',
    'empty' => 'Nothing has been counted yet. Cron does that; the first charts are here after its next run.',

    'active_members' => 'Active members',
    'registrations' => 'New members',
    'posts' => 'Posts',
    'threads' => 'New threads',
    'reactions' => 'Reactions',
    'per_day' => 'a day on average',

    // Against the time before; {share} is a share such as 0.12.
    'change_up_30d' => '{share, number, percent} more than in the 30 days before',
    'change_down_30d' => '{share, number, percent} fewer than in the 30 days before',
    'change_none_30d' => 'As many as in the 30 days before',
    'change_up_13w' => '{share, number, percent} more than in the 13 weeks before',
    'change_down_13w' => '{share, number, percent} fewer than in the 13 weeks before',
    'change_none_13w' => 'As many as in the 13 weeks before',
    'change_up_12m' => '{share, number, percent} more than a year earlier',
    'change_down_12m' => '{share, number, percent} fewer than a year earlier',
    'change_none_12m' => 'As many as a year earlier',
    'change_unknown' => 'Nothing to compare with',

    'chart_label' => '{name} from {from} to {to}: {total}. The most: {most} ({peak}).',
    'chart_label_empty' => '{name} from {from} to {to}: {total}.',
    'name_so_far' => '{name}, so far',
    'so_far' => 'so far',
    'unknown' => 'not recorded',
    'as_table' => 'Show as a table',
    'period' => 'Period',
    'hint' => 'Days begin at midnight UTC, and the last one shown is yesterday. Deleted posts and those waiting for approval are not counted. Who was active is known since the board has kept count of it.',
    'forums' => 'Busiest forums',
    'members' => 'Most active members',
];
