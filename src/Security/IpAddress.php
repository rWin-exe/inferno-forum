<?php

declare(strict_types=1);

namespace Inferno\Security;

/**
 * IPv4/IPv6 helpers (CIDR matching for trusted proxies and bans).
 */
final class IpAddress
{
    public static function isValid(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * What a limit or a block per visitor should count: an IPv4 address, or
     * the /64 network of an IPv6 address (one connection usually has a whole
     * /64). An IPv4 address written as IPv6 (::ffff:192.0.2.1), as servers
     * listening on both report it, counts as the IPv4 address: otherwise
     * every such visitor would fall into the same network.
     */
    public static function subnet(string $ip): string
    {
        $bytes = @inet_pton($ip);
        if ($bytes === false || strlen($bytes) !== 16) {
            return $ip;
        }
        if (str_starts_with($bytes, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($bytes, 12));
        }
        return (string) inet_ntop(substr($bytes, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    public static function inRange(string $ip, string $range): bool
    {
        $address = @inet_pton($ip);
        if ($address === false) {
            return false;
        }
        $parts = explode('/', $range, 2);
        $subnet = $parts[0];
        $bits = $parts[1] ?? null;
        $network = @inet_pton($subnet);
        if ($network === false || strlen($network) !== strlen($address)) {
            return false;
        }
        $maxBits = strlen($address) * 8;
        $bits = $bits === null ? $maxBits : clamp((int) $bits, 0, $maxBits);

        $bytes = intdiv($bits, 8);
        if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }
        $remaining = $bits % 8;
        if ($remaining === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remaining)) & 0xFF;
        return (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    /**
     * @param list<string> $ranges
     */
    public static function inAnyRange(string $ip, array $ranges): bool
    {
        return array_any($ranges, static fn (string $range): bool => self::inRange($ip, $range));
    }
}
