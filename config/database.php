<?php

declare(strict_types=1);

return [
    // sqlite | mysql | pgsql
    'driver' => 'sqlite',
    'database' => dirname(__DIR__) . '/storage/inferno.sqlite',
    'host' => '127.0.0.1',
    'port' => null,
    'username' => null,
    'password' => null,
    'socket' => null,
    // MySQL/PostgreSQL: keep connections open across requests (one per PHP-FPM
    // worker). Saves the connect + authentication round trips on every request;
    // make sure the server allows at least pm.max_children connections.
    'persistent' => false,
];
