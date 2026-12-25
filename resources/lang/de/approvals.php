<?php

declare(strict_types=1);

return [
    // Die Warteschlange
    'filter_all' => 'Alle',
    'filter_threads' => 'Neue Themen',
    'filter_replies' => 'Antworten',
    'filter_reported' => 'Nach Meldungen',
    'none_match' => 'Nichts Passendes wartet.',
    'new_thread' => 'Neues Thema',
    'reply' => 'Antwort',
    'written' => 'Geschrieben: {time}',
    'held' => 'Zurückgehalten: {time}',
    'author_since' => 'Mitglied seit {date}',
    'author_messages' => '{count, plural, =0 {Noch keine Beiträge} one {# Beitrag} other {# Beiträge}}',
    'show_all' => 'Ganzen Beitrag anzeigen',
    'select' => '„{title}“ von {author} auswählen',
    'selected' => 'Ausgewählte Einträge:',
    // Entscheiden
    'reject' => 'Ablehnen',
    'reject_confirm' => 'Jetzt ablehnen',
    'reject_title' => '{count, plural, one {# Eintrag ablehnen} other {# Einträge ablehnen}}',
    'reject_lead' => 'Was du ablehnst, wird gelöscht. Wer gelöschte Inhalte wiederherstellen darf, kann es noch zurückholen.',
    'approved' => '{done, plural, =0 {Nichts freigeschaltet} one {# Eintrag freigeschaltet} other {# Einträge freigeschaltet}}{skipped, plural, =0 {.} other {; # übersprungen (schon entschieden oder nicht erlaubt).}}',
    'rejected' => '{done, plural, =0 {Nichts abgelehnt} one {# Eintrag abgelehnt} other {# Einträge abgelehnt}}{skipped, plural, =0 {.} other {; # übersprungen (schon entschieden oder nicht erlaubt).}}',
    // Auf der Moderationsseite
    'waiting' => '{count, plural, one {# Eintrag wartet} other {# Einträge warten}} auf eine Entscheidung. Ältester Eintrag: {time}.',
    'waiting_reported' => '{count, plural, one {# nach Meldungen zurückgehalten} other {# nach Meldungen zurückgehalten}}',
    // Warum etwas wartet
    'reason_forum' => 'Neue Beiträge in diesem Forum warten auf Freischaltung.',
    'reason_new_member' => 'Einer der ersten Beiträge dieses Mitglieds.',
    'reason_links' => 'Beitrag eines neuen Mitglieds mit {detail, plural, one {# Link} other {# Links}}.',
    'reason_filter' => 'Enthält das gefilterte Wort „{detail}“.',
    'reason_warning' => 'Die Beiträge dieses Mitglieds warten wegen Verwarnungen.',
    'reason_extension' => 'Von einer Erweiterung zurückgehalten.',
];
