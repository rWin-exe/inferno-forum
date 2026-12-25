<?php

declare(strict_types=1);

return [
    // smtp | php (PHP's mail(), as hosting packages offer it) | log (writes messages to storage/mail,
    // for development)
    'transport' => 'log',
    'from_address' => 'no-reply@localhost',
    'from_name' => 'Inferno Forum',
    'smtp' => [
        'host' => 'localhost',
        'port' => 587,
        // tls (STARTTLS) | ssl (implicit TLS) | none
        'encryption' => 'tls',
        'username' => '',
        'password' => '',
        'timeout' => 10,
    ],
    // E-mails that cannot be delivered come back to from_address, or to the address given
    // here. From a mailbox of its own the board learns which addresses do not work
    // (docs/DEPLOYMENT.md, "E-mails that come back").
    'returned' => [
        'address' => '',
        // Whether that address also takes e-mails with a mark: returned+0f3c...@example.org
        'plus_tags' => false,
        'pop3' => [
            'host' => '',
            'port' => 995,
            // ssl (implicit TLS) | tls (STLS) | none
            'encryption' => 'ssl',
            'username' => '',
            'password' => '',
        ],
    ],
];
