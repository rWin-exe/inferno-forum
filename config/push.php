<?php

declare(strict_types=1);

return [
    // Push services the board delivers to. Each browser picks its own service;
    // the board only sends to these hosts ("*." also matches subdomains), so a
    // subscription can never make the server request an arbitrary address.
    'hosts' => [
        'fcm.googleapis.com',
        'updates.push.services.mozilla.com',
        'web.push.apple.com',
        '*.push.apple.com',
        '*.notify.windows.com',
    ],
    // Seconds to wait for a push service before trying again later.
    'timeout' => 10,
];
