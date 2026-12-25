<?php

declare(strict_types=1);

return [
    'session' => [
        // Idle lifetime of a signed-in session without "stay logged in".
        'lifetime_minutes' => 24 * 60,
        // Idle lifetime of a guest session.
        'guest_lifetime_minutes' => 120,
        'remember_days' => 30,
    ],
    'password' => [
        'min_length' => 10,
        // Argon2id cost parameters (memory in KiB).
        'memory_cost' => 65536,
        'time_cost' => 3,
        'threads' => 1,
    ],
    // Additional Content-Security-Policy sources, e.g. ['img-src' => ['https://i.imgur.com']]
    'csp_extra' => [],
    'hsts' => true,
];
