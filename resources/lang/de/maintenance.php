<?php

declare(strict_types=1);

// Das Forum für Wartungsarbeiten schließen (Admin-Bereich → Wartung).
return [
    'title' => 'Wartung',
    'lead' => 'Solange das Forum geschlossen ist, können es nur Administratoren und die Gruppen nutzen, die ein geschlossenes Forum nutzen dürfen (standardmäßig Moderatoren). Alle anderen sehen deine Nachricht und, wenn du sie angibst, wann das Forum voraussichtlich wieder da ist. Anmelden bleibt möglich, und Hintergrundaufgaben laufen weiter.',
    'state_open' => 'Das Forum ist geöffnet.',
    'state_closed' => 'Das Forum ist geschlossen.',
    'state_expected' => 'Voraussichtlich wieder da:',
    'state_overdue' => 'Das voraussichtliche Ende ist vorbei:',
    'close' => 'Forum schließen',
    'close_hint' => 'Besucher und Mitglieder sehen eine Seite, die sagt, dass das Forum geschlossen ist. Suchmaschinen erfahren, dass sie später wiederkommen sollen.',
    'message' => 'Nachricht',
    'message_hint' => 'Wird Besuchern angezeigt, solange das Forum geschlossen ist. Leer lassen für einen Standardhinweis in der Sprache der jeweiligen Besucher.',
    'duration' => 'Voraussichtlich wieder da',
    'duration_hint' => 'Nur eine Schätzung für Besucher: Das Forum öffnet nicht von selbst wieder.',
    'duration_keep' => 'Beibehalten: {time}',
    'duration_none' => 'Unbekannt',
    'duration_minutes' => '{count, plural, one {In # Minute} other {In # Minuten}}',
    'duration_hours' => '{count, plural, one {In # Stunde} other {In # Stunden}}',
    'duration_day' => 'In einem Tag',
    'preview' => 'Vorschau',
    'preview_notice' => 'Vorschau: So sehen Besucher die Seite, solange das Forum geschlossen ist.',
    'preview_back' => 'Zurück zur Wartung',
    'saved' => 'Gespeichert.',
    'closed_now' => 'Das Forum ist geschlossen. Jetzt kann es nur noch das Team nutzen.',
    'opened_now' => 'Das Forum ist wieder geöffnet.',
    'error_message_long' => 'Die Nachricht darf höchstens {max, number} Zeichen haben.',
    'notice_closed' => 'Das Forum ist geschlossen: Nur das Team kann es nutzen.',
    'notice_manage' => 'Wartungseinstellungen',
];
