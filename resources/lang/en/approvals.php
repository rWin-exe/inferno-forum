<?php

declare(strict_types=1);

return [
    // The queue
    'filter_all' => 'All',
    'filter_threads' => 'New threads',
    'filter_replies' => 'Replies',
    'filter_reported' => 'After reports',
    'none_match' => 'Nothing that matches is waiting.',
    'new_thread' => 'New thread',
    'reply' => 'Reply',
    'written' => 'Written: {time}',
    'held' => 'Held: {time}',
    'author_since' => 'Member since {date}',
    'author_messages' => '{count, plural, =0 {No messages yet} one {# message} other {# messages}}',
    'show_all' => 'Show the whole message',
    'select' => 'Select “{title}” by {author}',
    'selected' => 'Selected entries:',
    // Deciding
    'reject' => 'Reject',
    'reject_confirm' => 'Reject now',
    'reject_title' => '{count, plural, one {Reject # entry} other {Reject # entries}}',
    'reject_lead' => 'What is rejected is deleted. Moderators who may restore deleted content can still bring it back.',
    'approved' => '{done, plural, =0 {Nothing approved} one {# entry approved} other {# entries approved}}{skipped, plural, =0 {.} other {; # skipped (already decided, or not allowed).}}',
    'rejected' => '{done, plural, =0 {Nothing rejected} one {# entry rejected} other {# entries rejected}}{skipped, plural, =0 {.} other {; # skipped (already decided, or not allowed).}}',
    // On the moderation page
    'waiting' => '{count, plural, one {# entry waits} other {# entries wait}} for a decision. Oldest: {time}.',
    'waiting_reported' => '{count, plural, one {# was held after reports} other {# were held after reports}}',
    // Why something waits
    'reason_forum' => 'New messages in this forum wait for approval.',
    'reason_new_member' => 'One of the member’s first messages.',
    'reason_links' => 'A new member’s message with {detail, plural, one {# link} other {# links}}.',
    'reason_filter' => 'Contains the filtered word “{detail}”.',
    'reason_warning' => 'The member’s messages wait because of warnings.',
    'reason_extension' => 'Held by an extension.',
];
