<?php

declare(strict_types=1);

// Closing the board for maintenance (Admin CP → Maintenance).
return [
    'title' => 'Maintenance',
    'lead' => 'While the board is closed, only administrators and groups allowed to use a closed board (moderators by default) can use it. Everyone else sees your message and, if you give one, when the board expects to be back. Signing in stays possible, and background tasks keep running.',
    'state_open' => 'The board is open.',
    'state_closed' => 'The board is closed.',
    'state_expected' => 'Expected back:',
    'state_overdue' => 'The expected end has passed:',
    'close' => 'Close the board',
    'close_hint' => 'Visitors and members get a page that says the board is closed. Search engines are told to come back later.',
    'message' => 'Message',
    'message_hint' => 'Shown to visitors while the board is closed. Leave it empty for a standard message in each visitor’s language.',
    'duration' => 'Expected back',
    'duration_hint' => 'Only an estimate for visitors: the board does not reopen by itself.',
    'duration_keep' => 'Keep: {time}',
    'duration_none' => 'Not known',
    'duration_minutes' => '{count, plural, one {In # minute} other {In # minutes}}',
    'duration_hours' => '{count, plural, one {In # hour} other {In # hours}}',
    'duration_day' => 'In a day',
    'preview' => 'Preview',
    'preview_notice' => 'Preview: this is what visitors see while the board is closed.',
    'preview_back' => 'Back to maintenance',
    'saved' => 'Saved.',
    'closed_now' => 'The board is closed. Only the team can use it now.',
    'opened_now' => 'The board is open again.',
    'error_message_long' => 'The message can have at most {max, number} characters.',
    'notice_closed' => 'The board is closed: only the team can use it.',
    'notice_manage' => 'Maintenance settings',
];
