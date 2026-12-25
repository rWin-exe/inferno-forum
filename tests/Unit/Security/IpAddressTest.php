<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Security;

use Inferno\Security\IpAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IpAddressTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function subnets(): iterable
    {
        yield 'IPv4' => ['192.0.2.9', '192.0.2.9'];
        yield 'IPv6 counts by its /64' => ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::/64'];
        yield 'another address in the same /64' => ['2001:db8:1:2:ffff::1', '2001:db8:1:2::/64'];
        yield 'IPv4 written as IPv6' => ['::ffff:192.0.2.1', '192.0.2.1'];
        yield 'IPv4 written as IPv6 in hex' => ['::ffff:c000:201', '192.0.2.1'];
        yield 'not an address' => ['nonsense', 'nonsense'];
    }

    #[DataProvider('subnets')]
    public function testVisitorsAreCountedByAddressOrIpv6Network(string $ip, string $subnet): void
    {
        self::assertSame($subnet, IpAddress::subnet($ip));
    }

    public function testRangesMatchBothFamiliesBitByBit(): void
    {
        self::assertTrue(IpAddress::inRange('10.1.2.3', '10.0.0.0/8'));
        self::assertFalse(IpAddress::inRange('11.1.2.3', '10.0.0.0/8'));
        self::assertTrue(IpAddress::inRange('192.168.1.130', '192.168.1.128/25'));
        self::assertFalse(IpAddress::inRange('192.168.1.127', '192.168.1.128/25'));
        self::assertTrue(IpAddress::inRange('2001:db8::1', '2001:db8::/32'));
        self::assertFalse(IpAddress::inRange('2001:db8::1', '10.0.0.0/8'));
        self::assertTrue(IpAddress::inRange('192.0.2.1', '192.0.2.1'));
    }
}
