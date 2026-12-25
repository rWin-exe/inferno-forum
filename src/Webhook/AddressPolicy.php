<?php

declare(strict_types=1);

namespace Inferno\Webhook;

/**
 * Whether the server may connect to an address on an administrator's
 * behalf: only globally reachable unicast addresses. PHP's global-range
 * filter is the base; multicast and IPv6 forms that embed an IPv4 address
 * (NAT64, 6to4) are checked on top, as they can point back inside.
 */
final class AddressPolicy
{
    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $bytes = inet_pton($ip);
        if ($bytes === false) {
            return false;
        }
        if (strlen($bytes) === 4) {
            // Multicast (224/4) and the reserved block above it.
            return ord($bytes[0]) < 224;
        }
        $first = ord($bytes[0]);
        if ($first === 0xff) {
            return false; // IPv6 multicast
        }
        if (str_starts_with($bytes, "\x00\x64\xff\x9b" . str_repeat("\x00", 8))) {
            return self::isPublic((string) inet_ntop(substr($bytes, 12, 4))); // NAT64 (64:ff9b::/96)
        }
        if (str_starts_with($bytes, "\x20\x02")) {
            return self::isPublic((string) inet_ntop(substr($bytes, 2, 4))); // 6to4 (2002::/16)
        }
        if (str_starts_with($bytes, "\x20\x01\x00\x00")) {
            return false; // Teredo (2001::/32)
        }
        return true;
    }

    /**
     * Addresses inside private networks (RFC 1918, the shared address space
     * 100.64/10 and unique local IPv6 addresses), which a board on an intranet
     * may be allowed to reach. Never loopback, link-local (where clouds answer
     * with their metadata), unspecified or multicast addresses.
     */
    public static function isPrivateNetwork(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $bytes = (string) inet_pton($ip);
        if (strlen($bytes) === 16 && str_starts_with($bytes, str_repeat("\x00", 10) . "\xff\xff")) {
            $bytes = substr($bytes, 12); // IPv4-mapped
        }
        if (strlen($bytes) === 4) {
            [$a, $b] = [ord($bytes[0]), ord($bytes[1])];
            return $a === 10 || ($a === 172 && $b >= 16 && $b <= 31) || ($a === 192 && $b === 168) || ($a === 100 && $b >= 64 && $b <= 127);
        }
        return (ord($bytes[0]) & 0xfe) === 0xfc; // fc00::/7
    }
}
