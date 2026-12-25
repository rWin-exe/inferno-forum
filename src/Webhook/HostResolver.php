<?php

declare(strict_types=1);

namespace Inferno\Webhook;

/** Looks up the addresses of a host name (A and AAAA records). */
interface HostResolver
{
    /**
     * @return list<string> IPv4 and IPv6 addresses; empty when the name does not resolve
     */
    public function resolve(string $host): array;
}
