<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Media;

use Inferno\Media\CurlOembedLookup;
use Inferno\Tests\Support\LocalImageServer;
use Inferno\Webhook\HostResolver;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Asking a video site for a preview frame over oEmbed, against a real HTTP
 * server on this machine. The server's address is trusted explicitly, as in
 * the image fetcher's tests; without that it must not be asked.
 */
#[RequiresPhpExtension('curl')]
final class CurlOembedLookupTest extends TestCase
{
    use LocalImageServer;

    /**
     * @param list<string> $trusted
     */
    private function lookup(array $trusted = ['127.0.0.1']): CurlOembedLookup
    {
        $resolver = new class implements HostResolver {
            public function resolve(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : [];
            }
        };
        return new CurlOembedLookup($resolver, anyPort: true, trustedAddresses: $trusted);
    }

    public function testReadsTheFrameFromTheAnswer(): void
    {
        $frame = $this->lookup()->thumbnail($this->url('/oembed'), 'https://vimeo.com/76979871');
        self::assertNotNull($frame);
        self::assertStringStartsWith('https://i.vimeocdn.com/video/1.jpg?', $frame);
        parse_str((string) parse_url($frame, PHP_URL_QUERY), $seen);
        self::assertSame('url=https%3A%2F%2Fvimeo.com%2F76979871&width=640&format=json', $seen['asked']);
        self::assertSame('application/json', $seen['accept']);
    }

    public function testAnswersWithoutAUsableFrameGiveNone(): void
    {
        foreach (['/oembed-without-frame', '/oembed-odd-frame', '/oembed-broken', '/oembed-large', '/missing'] as $path) {
            self::assertNull($this->lookup()->thumbnail($this->url($path), 'https://vimeo.com/76979871'), $path);
        }
    }

    public function testPrivateAddressesAreNotAsked(): void
    {
        self::assertNull($this->lookup(trusted: [])->thumbnail($this->url('/oembed'), 'https://vimeo.com/76979871'));
    }
}
