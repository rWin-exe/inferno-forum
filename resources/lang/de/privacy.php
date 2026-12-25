<?php

declare(strict_types=1);

return [
    'title' => 'Datenschutz',
    'deleted_member' => 'Gelöschtes Mitglied',
    'export_title' => 'Deine Daten herunterladen',
    'export_lead' => 'Ein ZIP-Archiv mit deinem Profil und deinen Einstellungen, Themen, Beiträgen, Nachrichten in Unterhaltungen, Reaktionen, Lesezeichen, beobachteten Inhalten, Umfrage-Stimmen, Verwarnungen, Anmeldeverlauf und den Dateien, die du hochgeladen hast – in JSON-Dateien, die andere Programme lesen können.',
    'export_button' => 'Meine Daten herunterladen',
    'export_limit' => 'Du kannst deine Daten dreimal am Tag herunterladen.',
    'export_readme' => "Deine persönlichen Daten aus {board}\n\nKonto: {name}\nExportiert: {date}\n\naccount.json – Profil, Einstellungen und Statistik\nthreads.json – Themen, die du begonnen hast\nthread_fields.json – was deine Themen zu den Themenfeldern ihrer Foren angeben, etwa einen Preis\nposts.json – deine Beiträge, so wie du sie geschrieben hast\nscheduled_threads.json – Themen, die du geplant hast und die noch nicht erschienen sind\nearly_posts.json – Texte, die du vor dem Anmelden geschrieben hast und die noch nicht erschienen sind\npost_versions.json – frühere Fassungen bearbeiteter Beiträge\nconversation_messages.json – deine Nachrichten in privaten Unterhaltungen\nreactions.json – Reaktionen, die du vergeben hast\nhelpful_votes.json – Antworten, die du als hilfreich bewertet hast\nsuggestion_votes.json – Vorschläge, die du unterstützt\nbookmarks.json – deine Lesezeichen und Notizen\nwatched_threads.json, watched_forums.json, followed_tags.json – was du beobachtest und wem du folgst\nignored_members.json, ignored_forums.json – Mitglieder und Foren, die du ignorierst\nfollowing.json – Mitglieder, denen du folgst\nprofile_posts.json – was du auf Profile geschrieben hast\npoll_votes.json – deine Stimmen in Umfragen\nwarnings.json – Verwarnungen, die du erhalten hast\nreply_bans.json – Themen, in denen dich ein Moderator vom Antworten ausgeschlossen hat\naccepted_terms.json – die Fassungen der Nutzungsbedingungen und Datenschutzerklärung, denen du zugestimmt hast\naccepted_forum_rules.json – Foren, deren Regeln du zugestimmt hast\ngroup_requests.json – Gruppen, denen du beitreten wolltest, mit den Antworten\nled_groups.json – Gruppen, die du leitest\ninvitations.json, invited_members.json – deine Einladungen und wer mit ihnen dazugekommen ist\ntrophies.json – Trophäen, die du erhalten hast\npasskeys.json – deine Passkeys (Namen und Daten, keine Schlüssel)\napi_keys.json – API-Schlüssel, die in deinem Namen handeln (Namen, Bereiche und Daten, nie die Schlüssel selbst)\nconnected_accounts.json – verknüpfte Konten bei anderen Diensten, mit denen du dich anmeldest (Anbieter, Kennung und Adresse)\npush_devices.json – Browser, die deine Push-Benachrichtigungen erhalten\nemails.json – welche Arten von E-Mails dir das Forum zuletzt geschickt hat und ob sie ankamen\nsign_ins.json – Anmeldeversuche bei deinem Konto\nip_addresses.json – jede IP-Adresse, die das Forum von dir speichert, mit Anlass und Zeit\nsessions.json – wo du gerade angemeldet bist\nregistration_request.json – was du bei deiner Registrierung geschrieben hast, falls das Forum neue Mitglieder freischaltet\ncontact_messages.json – was du dem Team über das Kontaktformular geschrieben hast, mit den Antworten\ndrafts.json – nicht abgeschickte Entwürfe\nsaved_replies.json – deine Textbausteine, falls du zum Team gehörst\nuploads.json und uploads/ – Dateien, die du angehängt hast\navatar.webp – dein Avatar, falls du einen festgelegt hast\n\nZeiten sind in UTC angegeben (ISO 8601).\n",
    'delete_title' => 'Konto löschen',
    'delete_lead_grace' => 'Dein Konto wird {days, plural, one {# Tag} other {# Tage}} nach deinem Antrag gelöscht. Bis dahin kannst du dich anmelden und es behalten.',
    'delete_lead_now' => 'Dein Konto wird gelöscht, sobald du bestätigst.',
    'delete_goes' => 'Dein Profil, deine E-Mail-Adresse, dein Passwort, deine Einstellungen, dein Anmeldeverlauf und deine IP-Adressen werden gelöscht, ebenso deine Lesezeichen, beobachteten Inhalte, Benachrichtigungen, Entwürfe und die Reaktionen, die du vergeben hast.',
    'delete_content_kept' => 'Deine Themen und Beiträge bleiben erhalten und erscheinen als von „Gelöschtes Mitglied“ verfasst.',
    'delete_content_removed' => 'Deine Beiträge werden entfernt, ebenso die von dir begonnenen Themen, auf die niemand geantwortet hat. Themen mit Antworten anderer behalten deinen Eröffnungsbeitrag, ohne deinen Namen.',
    'delete_conversations' => 'Private Unterhaltungen bleiben für die anderen Teilnehmenden lesbar, ohne deinen Namen.',
    'understood' => 'Mir ist klar, dass ein gelöschtes Konto nicht wiederhergestellt werden kann.',
    'confirm_required' => 'Bitte bestätige, dass dir das klar ist.',
    'delete_button' => 'Mein Konto löschen',
    'scheduled' => 'Dein Konto wird am {date} gelöscht. Wir haben dir dazu eine E-Mail geschickt.',
    'scheduled_notice' => 'Dein Konto wird am {date} gelöscht. Bis dahin kannst du es behalten.',
    'cancel_button' => 'Mein Konto behalten',
    'cancelled' => 'Dein Konto wird nicht gelöscht.',
    'deleted_now' => 'Dein Konto wurde gelöscht.',
    'refused_staff' => 'Konten des Teams können nicht gelöscht werden. Bitte eine Administratorin oder einen Administrator, dir die Team-Rechte zuerst zu entziehen.',
    'pending_banner' => 'Dein Konto ist zur Löschung vorgemerkt.',
];
