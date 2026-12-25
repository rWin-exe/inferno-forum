<?php

declare(strict_types=1);

namespace Inferno\Discovery;

/**
 * Delivers one IndexNow submission and reports the HTTP status of the
 * answer. Throws when the service cannot be reached at all.
 */
interface IndexNowTransport
{
    public function post(string $url, string $json): int;
}
