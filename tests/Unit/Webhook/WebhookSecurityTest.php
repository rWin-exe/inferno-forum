<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Webhook;

use Inferno\Webhook\AddressPolicy;
use Inferno\Webhook\WebhookSignature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where webhooks may connect, and how receivers check that a request comes
 * from the board.
 */
final class WebhookSecurityTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addresses(): iterable
    {
        foreach (['93.184.215.14', '8.8.8.8', '2606:4700::1111', '64:ff9b::808:808'] as $public) {
            yield $public => [$public, true];
        }
        foreach ([
            '127.0.0.1', '10.0.0.5', '172.16.3.4', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0',
            '224.0.0.1', '255.255.255.255', '198.18.0.1', '192.0.2.10', '::1', '::', 'fe80::1', 'fc00::1',
            'ff02::1', '::ffff:127.0.0.1', '64:ff9b::7f00:1', '2002:c0a8:101::1', '2001:0:4136:e378::1', '2001:db8::1',
        ] as $private) {
            yield $private => [$private, false];
        }
    }

    #[DataProvider('addresses')]
    public function testOnlyPubliclyRoutableAddressesAreAllowed(string $ip, bool $public): void
    {
        self::assertSame($public, AddressPolicy::isPublic($ip));
    }

    public function testPrivateNetworksAreToldApartFromLoopbackAndLinkLocal(): void
    {
        foreach (['10.0.0.5', '172.16.3.4', '172.31.255.1', '192.168.1.1', '100.64.0.1', 'fc00::1', 'fd12:3456::1', '::ffff:10.0.0.1'] as $ip) {
            self::assertTrue(AddressPolicy::isPrivateNetwork($ip), $ip);
        }
        foreach (['127.0.0.1', '169.254.169.254', '0.0.0.0', '172.32.0.1', '100.128.0.1', '224.0.0.1', '8.8.8.8',
            '::1', '::', 'fe80::1', 'ff02::1', '::ffff:127.0.0.1', '2606:4700::1111', 'not an address'] as $ip) {
            self::assertFalse(AddressPolicy::isPrivateNetwork($ip), $ip);
        }
    }

    public function testSignaturesVerifyAndExpire(): void
    {
        $body = '{"event":"ping"}';
        $header = WebhookSignature::sign('whsec_test', 1_800_000_000, $body);
        self::assertMatchesRegularExpression('/^t=1800000000,v1=[0-9a-f]{64}$/', $header);
        self::assertSame(hash_hmac('sha256', '1800000000.' . $body, 'whsec_test'), substr($header, 16));

        self::assertTrue(WebhookSignature::verify('whsec_test', $header, $body, 1_800_000_100));
        self::assertFalse(WebhookSignature::verify('whsec_other', $header, $body, 1_800_000_100), 'Wrong secret');
        self::assertFalse(WebhookSignature::verify('whsec_test', $header, $body . ' ', 1_800_000_100), 'Changed body');
        self::assertFalse(WebhookSignature::verify('whsec_test', $header, $body, 1_800_000_301), 'Too old: a replay');
        self::assertFalse(WebhookSignature::verify('whsec_test', 'v1=abc', $body, 1_800_000_000));
    }
}
