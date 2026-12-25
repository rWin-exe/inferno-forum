<?php

declare(strict_types=1);

return [
    'title' => 'Statistik',
    'range' => 'Zeitraum',
    'range_30d' => '30 Tage',
    'range_13w' => '13 Wochen',
    'range_12m' => '12 Monate',
    'range_all' => 'Gesamte Zeit',
    'export' => 'Als CSV herunterladen',
    'empty' => 'Es wurde noch nichts gezählt. Das erledigt Cron; nach dem nächsten Lauf stehen hier die ersten Diagramme.',

    'active_members' => 'Aktive Mitglieder',
    'registrations' => 'Neue Mitglieder',
    'posts' => 'Beiträge',
    'threads' => 'Neue Themen',
    'reactions' => 'Reaktionen',
    'per_day' => 'pro Tag im Schnitt',

    // Against the time before; {share} is a share such as 0.12.
    'change_up_30d' => '{share, number, percent} mehr als in den 30 Tagen davor',
    'change_down_30d' => '{share, number, percent} weniger als in den 30 Tagen davor',
    'change_none_30d' => 'So viele wie in den 30 Tagen davor',
    'change_up_13w' => '{share, number, percent} mehr als in den 13 Wochen davor',
    'change_down_13w' => '{share, number, percent} weniger als in den 13 Wochen davor',
    'change_none_13w' => 'So viele wie in den 13 Wochen davor',
    'change_up_12m' => '{share, number, percent} mehr als ein Jahr zuvor',
    'change_down_12m' => '{share, number, percent} weniger als ein Jahr zuvor',
    'change_none_12m' => 'So viele wie ein Jahr zuvor',
    'change_unknown' => 'Kein Vergleich möglich',

    'chart_label' => '{name} vom {from} bis {to}: {total}. Am meisten: {most} ({peak}).',
    'chart_label_empty' => '{name} vom {from} bis {to}: {total}.',
    'name_so_far' => '{name}, bisher',
    'so_far' => 'bisher',
    'unknown' => 'nicht erfasst',
    'as_table' => 'Als Tabelle zeigen',
    'period' => 'Zeitraum',
    'hint' => 'Die Tage beginnen um Mitternacht UTC; der letzte gezeigte ist gestern. Gelöschte Beiträge und solche, die auf Freischaltung warten, zählen nicht. Wer aktiv war, ist erst bekannt, seit das Forum darüber Buch führt.',
    'forums' => 'Meistgenutzte Foren',
    'members' => 'Aktivste Mitglieder',
];
