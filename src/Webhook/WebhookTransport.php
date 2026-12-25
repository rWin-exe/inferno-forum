<?php

declare(strict_types=1);

namespace Inferno\Webhook;

/** Sends one webhook request to an address that has already been checked. */
interface WebhookTransport
{
    /**
     * @param array{host: string, port: int, ip: string} $target
     * @param array<string, string> $headers
     * @return int the HTTP status
     * @throws \RuntimeException when the receiver cannot be reached
     */
    public function post(string $url, array $target, array $headers, string $body): int;
}
