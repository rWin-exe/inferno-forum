<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Push;

use Inferno\Push\PushEndpoints;
use Inferno\Push\PushSubscriptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only push services may be posted to: a subscription must never make the
 * server request an address of the attacker's choosing.
 */
final class PushEndpointsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function endpoints(): iterable
    {
        yield 'Chrome (FCM)' => ['https://fcm.googleapis.com/fcm/send/dKx7:APA91b', true];
        yield 'Firefox' => ['https://updates.push.services.mozilla.com/wpush/v2/gAAAAA', true];
        yield 'Safari' => ['https://web.push.apple.com/QGuQyavXutnMH', true];
        yield 'Edge (WNS)' => ['https://wns2-par02p.notify.windows.com/w/?token=BQYAAA', true];
        yield 'explicit port 443' => ['https://fcm.googleapis.com:443/fcm/send/x', true];
        yield 'plain HTTP' => ['http://fcm.googleapis.com/fcm/send/x', false];
        yield 'other port' => ['https://fcm.googleapis.com:8443/fcm/send/x', false];
        yield 'credentials' => ['https://user:pass@fcm.googleapis.com/fcm/send/x', false];
        yield 'look-alike host' => ['https://fcm.googleapis.com.evil.example/x', false];
        yield 'suffix without dot' => ['https://evilnotify.windows.com/w/', false];
        yield 'bare wildcard domain' => ['https://notify.windows.com/w/', false];
        yield 'internal address' => ['https://169.254.169.254/latest/meta-data', false];
        yield 'localhost' => ['https://localhost/push', false];
        yield 'not a URL' => ['fcm.googleapis.com/fcm/send/x', false];
        yield 'control character' => ["https://fcm.googleapis.com/fcm/send/x\n", false];
        yield 'too long' => ['https://fcm.googleapis.com/' . str_repeat('a', 2000), false];
    }

    #[DataProvider('endpoints')]
    public function testOnlyPushServicesAreAllowed(string $endpoint, bool $allowed): void
    {
        self::assertSame($allowed, new PushEndpoints()->allows($endpoint));
    }

    public function testHostsCanBeConfigured(): void
    {
        $endpoints = new PushEndpoints(['push.example.net']);
        self::assertTrue($endpoints->allows('https://push.example.net/push/JzLQ3raZJfFBR0aqvOMsLrt54w4rJUsV'));
        self::assertFalse($endpoints->allows('https://fcm.googleapis.com/fcm/send/x'));
        self::assertSame('https://push.example.net', PushEndpoints::audience('https://push.example.net/push/abc?x=1'));
    }

    public function testDevicesAreNamedFromTheUserAgent(): void
    {
        self::assertSame('Firefox · Linux', PushSubscriptions::device('Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0'));
        self::assertSame('Chrome · Android', PushSubscriptions::device('Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Mobile Safari/537.36'));
        self::assertSame('Edge · Windows', PushSubscriptions::device('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36 Edg/141.0.0.0'));
        self::assertSame('Safari · iOS', PushSubscriptions::device('Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1'));
        self::assertSame('', PushSubscriptions::device('curl/8.5'));
    }
}
