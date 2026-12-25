<?php

declare(strict_types=1);

namespace Inferno\Push;

/**
 * Delivers one request to a push service and reports its HTTP status.
 * Throws when the service cannot be reached at all.
 */
interface PushTransport
{
    /**
     * @param array<string, string> $headers
     */
    public function post(string $url, array $headers, string $body): int;
}
