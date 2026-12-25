<?php

declare(strict_types=1);

// Was mit einem Thema als Ganzem geschah, erzählt zwischen seinen Beiträgen.
// {actor} ist der Name eines Mitglieds oder „someone“, wo das Forum
// Moderatoren nicht nennt.
return [
    'someone' => 'Die Moderation',
    'quoted' => '„{title}“',
    'separator' => ', ',
    'scheduled' => 'Geplant',
    'lock' => '{actor} hat dieses Thema geschlossen',
    'unlock' => '{actor} hat dieses Thema geöffnet',
    'stick' => '{actor} hat dieses Thema angepinnt',
    'unstick' => '{actor} hat dieses Thema nicht mehr angepinnt',
    'sink' => '{actor} hat dieses Thema abgesenkt: Neue Antworten holen es nicht mehr nach oben',
    'unsink' => '{actor} hat das Absenken dieses Themas aufgehoben',
    'feature' => '{actor} hat dieses Thema hervorgehoben',
    'unfeature' => '{actor} hebt dieses Thema nicht mehr hervor',
    'move' => '{actor} hat dieses Thema von {from} nach {to} verschoben',
    'move_to' => '{actor} hat dieses Thema nach {to} verschoben',
    'move_from' => '{actor} hat dieses Thema aus {from} verschoben',
    'move_hidden' => '{actor} hat dieses Thema verschoben',
    'rename' => '{actor} hat den Titel von „{old}“ in „{new}“ geändert',
    'rename_hidden' => '{actor} hat den Titel in „{new}“ geändert',
    'merge' => '{actor} hat {count, plural, one {ein weiteres Thema} other {# weitere Themen}} mit diesem zusammengeführt: {titles}',
    'merge_hidden' => '{actor} hat {count, plural, one {ein weiteres Thema} other {# weitere Themen}} mit diesem zusammengeführt',
    'posts_in' => '{actor} hat {count, plural, one {# Beitrag} other {# Beiträge}} aus dem Thema {thread} hierher verschoben',
    'posts_in_hidden' => '{actor} hat {count, plural, one {# Beitrag} other {# Beiträge}} aus einem anderen Thema hierher verschoben',
    'posts_out' => '{actor} hat {count, plural, one {# Beitrag} other {# Beiträge}} in das Thema {thread} verschoben',
    'posts_out_hidden' => '{actor} hat {count, plural, one {# Beitrag} other {# Beiträge}} in ein anderes Thema verschoben',
    'split_out' => '{actor} hat {count, plural, one {# Beitrag} other {# Beiträge}} in ein neues Thema abgetrennt: {thread}',
    'split_out_hidden' => '{actor} hat {count, plural, one {# Beitrag} other {# Beiträge}} in ein neues Thema abgetrennt',
    'split' => '{actor} hat dieses Thema vom Thema {thread} abgetrennt',
    'split_hidden' => '{actor} hat dieses Thema von einem anderen Thema abgetrennt',
    'post_by' => 'einen Beitrag von {name}',
    'branch' => '{actor} hat auf {post} in einem neuen Thema geantwortet: {thread}',
    'branch_thread' => '{actor} hat in einem neuen Thema geantwortet: {thread}',
    'reply_origin' => '{actor} hat dieses Thema als Antwort auf {post} in {thread} begonnen',
    'status' => '{actor} hat den Status auf „{status}“ gesetzt',
    'status_duplicate' => '{actor} hat diesen Vorschlag als Duplikat markiert',
    'status_duplicate_of' => '{actor} hat diesen Vorschlag als Duplikat von {thread} markiert',
    'details' => '{actor} hat die Angaben geändert. {changes}',
    'details_changed' => '{field}: {to} (vorher {from})',
    'details_added' => '{field}: {to}',
    'details_removed' => '{field}: keine Angabe (vorher {from})',
];
