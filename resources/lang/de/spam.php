<?php

declare(strict_types=1);

return [
    'title' => 'Spam-Bereiniger',
    'lead' => 'Entfernt das Spam-Konto {name} in einem Schritt.',
    'summary' => '{messages, plural, one {# Beitrag} other {# Beiträge}} · dabei seit {joined}',
    'ban' => 'Konto dauerhaft sperren',
    'remove_content' => '{threads, plural, one {# Thema} other {# Themen}}{profile_posts, plural, =0 { und } other {, }}{posts, plural, one {# Antwort} other {# Antworten}}{profile_posts, plural, =0 {} one { und # Profilnachricht} other { und # Profilnachrichten}} löschen',
    'remove_content_hint' => 'Gelöschte Inhalte können von der Moderation wiederhergestellt werden. Stimmen für Vorschläge und hilfreiche Antworten werden endgültig zurückgezogen.',
    'remove_conversations' => '{count, plural, one {Die private Unterhaltung} other {Die # privaten Unterhaltungen}} löschen, die das Konto begonnen und auf die niemand geantwortet hat',
    'remove_conversations_hint' => 'Endgültig gelöscht, für alle Beteiligten. Unterhaltungen, in denen andere geschrieben haben, bleiben.',
    'clear_profile' => 'Profil leeren: Profilbild, Signatur, Über mich, Website und Titel',
    'block_domain' => 'Neue Registrierungen von {domain} sperren',
    'block_domain_hint' => 'Nur für Wegwerf- oder Spam-Domains, nie für gängige E-Mail-Anbieter.',
    'block_addresses' => 'Neue Konten von {count, plural, one {der IP-Adresse} other {den # IP-Adressen}} sperren, die das Konto in den letzten 30 Tagen genutzt hat',
    'block_addresses_hint' => 'Mitglieder mit diesen Adressen können sich weiter anmelden und schreiben. Eine IPv6-Adresse sperrt ihr ganzes /64-Netz.',
    'block_days' => 'Für wie viele Tage',
    'block_days_hint' => 'Höchstens {max, plural, one {# Tag} other {# Tage}}.',
    'addresses_shared' => '{count, plural, one {Eine genutzte Adresse bleibt} other {# genutzte Adressen bleiben}} außen vor, weil etablierte Mitglieder sie auch nutzen.',
    'ips' => 'In den letzten 30 Tagen genutzte IP-Adressen:',
    'ips_shared' => 'In den letzten 30 Tagen genutzt, auch von etablierten Mitgliedern:',
    'newcomers' => 'Weitere neue Konten haben diese Adressen benutzt. Vielleicht gehören sie derselben Person:',
    'submit' => 'Bereinigen',
    'confirm' => 'Das Konto {name} bereinigen?',
    'done' => 'Bereinigt: {threads, plural, one {# Thema} other {# Themen}}{profile_posts, plural, =0 { und } other {, }}{posts, plural, one {# Antwort} other {# Antworten}}{profile_posts, plural, =0 {} one { und # Profilnachricht} other { und # Profilnachrichten}} gelöscht{votes, plural, =0 {} one {, # Stimme zurückgezogen} other {, # Stimmen zurückgezogen}}{conversations, plural, =0 {} one {, # Unterhaltung entfernt} other {, # Unterhaltungen entfernt}}{addresses, plural, =0 {} one {, # Adresse für Registrierungen gesperrt} other {, # Adressen für Registrierungen gesperrt}}{skipped, plural, =0 {} other {; # Einträge übersprungen (keine Berechtigung)}}.',
    'refused_staff' => 'Teamkonten und dein eigenes Konto können nicht bereinigt werden.',
    'refused_established' => 'Dieses Mitglied hat mehr als {max, plural, one {# Beitrag} other {# Beiträge}}. Der Spam-Bereiniger entfernt nur neue Konten; nutze stattdessen die Mitgliederverwaltung.',
];
