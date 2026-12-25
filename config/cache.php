<?php

declare(strict_types=1);

/*
 * Where the board keeps cached data: settings, statistics, permission sets
 * and the version of the pages kept for guests. Override in config/local.php.
 *
 * "file" needs nothing and is the fastest choice on a single server.
 * "redis" shares one cache between several web servers, so a change made
 * through one of them reaches the others at once. If Redis cannot be
 * reached, the board keeps running without a cache.
 */
return [
    'driver' => 'file',
    'redis' => [
        // A host name or IP address, or the path of a Unix socket.
        'host' => '127.0.0.1',
        'port' => 6379,
        'database' => 0,
        // For Redis ACLs (6.0 and later); leave empty to sign in with the password alone.
        'username' => '',
        'password' => '',
        // Keys start with this, so several boards can share one Redis.
        'prefix' => 'inferno:',
        // Seconds to wait for Redis before carrying on without it.
        'timeout' => 1.0,
        // Encrypt the connection (many hosted Redis services require it).
        'tls' => false,
    ],
];
