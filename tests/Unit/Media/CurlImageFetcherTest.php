<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Media;

use Inferno\Media\CurlImageFetcher;
use Inferno\Media\ImageProxyException;
use Inferno\Tests\Support\LocalImageServer;
use Inferno\Webhook\HostResolver;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The image proxy's fetcher against a real HTTP server on this machine. The
 * server's address is trusted explicitly; every other private address must
 * be refused, also after a redirect.
 */
#[RequiresPhpExtension('curl')]
final class CurlImageFetcherTest extends TestCase
{
    use LocalImageServer;

    /**
     * @param array<string, list<string>> $names
     */
    private function fetcher(array $names = []): CurlImageFetcher
    {
        $resolver = new class ($names) implements HostResolver {
            /** @param array<string, list<string>> $names */
            public function __construct(private readonly array $names)
            {
            }

            public function resolve(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->names[$host] ?? []);
            }
        };
        return new CurlImageFetcher($resolver, anyPort: true, trustedAddresses: ['127.0.0.1']);
    }

    private function refusal(string $url, ?CurlImageFetcher $fetcher = null): ImageProxyException
    {
        try {
            ($fetcher ?? $this->fetcher())->fetch($url);
        } catch (ImageProxyException $e) {
            return $e;
        }
        self::fail("{$url} was fetched.");
    }

    public function testFetchesAnImageAndTellsItsTypeFromTheBytes(): void
    {
        $image = $this->fetcher()->fetch($this->url('/cat.png'));
        self::assertSame('image/png', $image->type);
        self::assertSame([4, 3], array_slice((array) getimagesizefromstring($image->body), 0, 2));
        self::assertSame('image/png', $this->fetcher()->fetch($this->url('/claims-jpeg'))->type);
    }

    public function testConnectsToTheAddressThatWasChecked(): void
    {
        // The name resolves to the server; the request still carries the name.
        $image = $this->fetcher(['images.example.org' => ['127.0.0.1']])->fetch($this->url('/cat.png', 'images.example.org'));
        self::assertSame('image/png', $image->type);
    }

    public function testFollowsAFewRedirectsAndChecksEachOne(): void
    {
        self::assertSame('image/png', $this->fetcher()->fetch($this->url('/redirect'))->type);
        self::assertSame('image/png', $this->fetcher()->fetch($this->url('/redirect-absolute'))->type);
        self::assertSame(404, $this->refusal($this->url('/loop'))->status);
        self::assertSame(403, $this->refusal($this->url('/to-private'))->status);
        self::assertSame(403, $this->refusal($this->url('/to-file'))->status);
    }

    public function testRefusesWhatIsNoImage(): void
    {
        self::assertSame(415, $this->refusal($this->url('/page'))->status);
        self::assertSame(415, $this->refusal($this->url('/drawing.svg'))->status);
        self::assertSame(404, $this->refusal($this->url('/missing'))->status);
    }

    public function testRefusesImagesThatAreTooLarge(): void
    {
        self::assertSame(413, $this->refusal($this->url('/large'))->status);
        self::assertSame(413, $this->refusal($this->url('/large-unannounced'))->status);
        self::assertSame(413, $this->refusal($this->url('/enormous.png'))->status);
    }

    public function testRefusesPrivateAndLocalAddresses(): void
    {
        $fetcher = $this->fetcher([
            'intranet.example.org' => ['10.1.2.3'],
            // One bad address is enough, wherever it is in the answer.
            'mixed.example.org' => ['127.0.0.1', '192.168.1.20'],
            'nowhere.example.org' => [],
        ]);
        foreach (['http://10.0.0.1/x.png', 'http://169.254.169.254/latest/meta-data', 'http://[::1]/x.png', 'http://[::ffff:10.0.0.1]/x.png',
            'http://localhost/x.png', 'http://printer.local/x.png', 'http://router/x.png', 'http://intranet.example.org/x.png', 'http://mixed.example.org/x.png'] as $url) {
            self::assertSame(403, $this->refusal($url, $fetcher)->status, $url);
        }
        self::assertSame(404, $this->refusal('http://nowhere.example.org/x.png', $fetcher)->status);
    }

    public function testBoardsOnAnIntranetReachPrivateNetworksButNeverLoopbackOrLinkLocal(): void
    {
        $intranet = new CurlImageFetcher(new class implements HostResolver {
            public function resolve(string $host): array
            {
                return match ($host) {
                    'files.corp' => ['10.20.30.40'],
                    'sneaky.corp' => ['10.20.30.40', '127.0.0.1'],
                    default => filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : [],
                };
            }
        }, allowPrivate: true);
        foreach (['http://127.0.0.1/x.png', 'http://[::1]/x.png', 'http://169.254.169.254/latest/meta-data', 'http://[fe80::1]/x.png',
            'http://[::ffff:127.0.0.1]/x.png', 'http://0.0.0.0/x.png', 'http://sneaky.corp/x.png'] as $url) {
            self::assertSame(403, $this->refusal($url, $intranet)->status, $url);
        }
        // Which addresses count as private networks is AddressPolicy's (WebhookSecurityTest);
        // fetching from one here would wait for a network this test cannot rely on.
    }

    public function testRefusesOtherSchemesPortsAndCredentials(): void
    {
        $strict = new CurlImageFetcher(new class implements HostResolver {
            public function resolve(string $host): array
            {
                return ['93.184.215.14'];
            }
        });
        foreach (['ftp://img.example.org/x.png', 'file:///etc/passwd', 'gopher://img.example.org/', 'http://user:pw@img.example.org/x.png', 'https://img.example.org:8443/x.png', 'http://img.example.org:22/'] as $url) {
            self::assertSame(403, $this->refusal($url, $strict)->status, $url);
        }
    }

    public function testIgnoresProxiesFromTheEnvironment(): void
    {
        // A proxy would look the name up itself, so it is never used.
        putenv('http_proxy=http://127.0.0.1:9');
        putenv('HTTP_PROXY=http://127.0.0.1:9');
        try {
            self::assertSame('image/png', $this->fetcher()->fetch($this->url('/cat.png'))->type);
        } finally {
            putenv('http_proxy');
            putenv('HTTP_PROXY');
        }
    }
}
