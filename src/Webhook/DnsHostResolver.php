<?php

declare(strict_types=1);

namespace Inferno\Webhook;

use Override;

final readonly class DnsHostResolver implements HostResolver
{
    #[Override]
    public function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $addresses = gethostbynamel($host) ?: [];
        foreach ((function_exists('dns_get_record') ? @dns_get_record($host, DNS_AAAA) : false) ?: [] as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $addresses[] = $record['ipv6'];
            }
        }
        return array_values(array_unique($addresses));
    }
}
