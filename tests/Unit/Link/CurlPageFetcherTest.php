<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Link;

use Inferno\Link\CurlPageFetcher;
use Inferno\Link\PageSummary;
use Inferno\Media\ImageProxyException;
use Inferno\Tests\Support\LocalImageServer;
use Inferno\Webhook\HostResolver;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** Reading pages for link cards, against a real HTTP server on this machine. */
#[RequiresPhpExtension('curl')]
final class CurlPageFetcherTest extends TestCase
{
    use LocalImageServer;

    /**
     * @param list<string> $trusted
     */
    private function fetcher(array $trusted = ['127.0.0.1']): CurlPageFetcher
    {
        $resolver = new class () implements HostResolver {
            public function resolve(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : [];
            }
        };
        return new CurlPageFetcher($resolver, anyPort: true, trustedAddresses: $trusted);
    }

    private function refusal(string $url, ?CurlPageFetcher $fetcher = null): int
    {
        try {
            ($fetcher ?? $this->fetcher())->fetch($url);
        } catch (ImageProxyException $e) {
            return $e->status;
        }
        self::fail("{$url} was fetched.");
    }

    public function testReadsAPageAfterARedirect(): void
    {
        $page = $this->fetcher()->fetch($this->url('/to-article'));
        self::assertSame($this->url('/article?from=redirect'), $page->url);
        self::assertSame('text/html; charset=ISO-8859-1', $page->contentType);
        self::assertStringContainsString('InfernoForum-LinkPreview', $page->html);
        self::assertSame('Grüße', PageSummary::of($page)?->title);
    }

    public function testReadsOnlyTheBeginningOfALongPage(): void
    {
        $page = $this->fetcher()->fetch($this->url('/long-page'));
        self::assertSame(CurlPageFetcher::MAX_BYTES, strlen($page->html));
        self::assertSame('Long', PageSummary::of($page)?->title);
    }

    public function testReadsNothingButPages(): void
    {
        self::assertSame(415, $this->refusal($this->url('/cat.png')));
        self::assertSame(415, $this->refusal($this->url('/large')), 'A large file is not downloaded either.');
        self::assertSame(415, $this->refusal($this->url('/oembed')));
        self::assertSame(404, $this->refusal($this->url('/missing')));
        self::assertSame(404, $this->refusal($this->url('/loop')));
    }

    public function testNeverAsksPrivateAddresses(): void
    {
        self::assertNotSame(415, $this->refusal($this->url('/to-private')));
        $this->refusal($this->url('/article'), $this->fetcher([]));
        $this->refusal('http://10.0.0.1/');
        $this->refusal('http://[::1]/');
        $this->refusal('ftp://example.com/');
    }
}
