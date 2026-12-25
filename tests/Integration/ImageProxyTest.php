<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Forum\MessageRenderer;
use Inferno\Media\ImageProxy;
use Inferno\Media\ImageProxyCache;
use Inferno\Media\ImageProxyException;
use Inferno\Media\RemoteImage;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\BoardDirectory;
use Time\Duration;

/**
 * Images from other sites in messages: served by the board through signed
 * addresses, cached, limited per visitor; or shown after consent, or as
 * links, as the board decides.
 */
final class ImageProxyTest extends ForumTestCase
{
    private const string CAT = 'https://img.example.org/cat.png';

    protected function setUp(): void
    {
        parent::setUp();
        self::removeImageCache();
        $this->images->responses[self::CAT] = new RemoteImage('image/png', self::png());
    }

    protected function tearDown(): void
    {
        self::removeImageCache();
        parent::tearDown();
    }

    private static function png(int $red = 200): string
    {
        $image = imagecreatetruecolor(4, 3);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $red, 80, 20));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    private function proxyUrl(string $url): string
    {
        return $this->app()->container->get(ImageProxy::class)->url($url);
    }

    private function threadWithImage(string $url = self::CAT): string
    {
        return '/threads/' . $this->startThread($this->memberClient('Painter'), 'Pictures', "Look:\n\n![A cat]({$url})") . '/pictures';
    }

    public function testPostsShowImagesFromOtherSitesThroughTheBoard(): void
    {
        $page = $this->client->get($this->threadWithImage())->assertOk();
        $proxied = BoardDirectory::strip($this->proxyUrl(self::CAT));
        self::assertStringStartsWith('/proxy/image?u=', $proxied);
        $page->assertSee('<img src="' . htmlspecialchars($proxied) . '" alt="A cat" loading="lazy" decoding="async">');
        $page->assertDontSee('src="https://img.example.org');
        // Browsers may load images from the board only.
        self::assertMatchesRegularExpression("/img-src 'self' data: blob:(;|$)/", (string) $page->header('Content-Security-Policy'));

        $image = $this->client->get($proxied)->assertOk();
        self::assertSame(self::png(), $image->body());
        self::assertSame('image/png', $image->header('Content-Type'));
        self::assertSame('nosniff', $image->header('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $image->header('Content-Security-Policy'));
        self::assertSame('public, max-age=86400', $image->header('Cache-Control'));
        self::assertSame([self::CAT], $this->images->fetched);

        // From the cache for everyone after that, and not modified for browsers that have it.
        $this->newClient()->get($proxied)->assertOk();
        $this->client->get($proxied, ['If-None-Match' => (string) $image->header('ETag')])->assertStatus(304);
        self::assertCount(1, $this->images->fetched);
    }

    public function testOnlyAddressesTheBoardSignedAreFetched(): void
    {
        $proxied = $this->proxyUrl(self::CAT);
        parse_str((string) parse_url($proxied, PHP_URL_QUERY), $query);
        $other = rtrim(strtr(base64_encode('https://evil.example.org/x.png'), '+/', '-_'), '=');
        $this->client->get('/proxy/image?u=' . $other . '&s=' . $query['s'])->assertStatus(404);
        $this->client->get('/proxy/image?u=' . $query['u'] . '&s=AAAAAAAAAAAAAAAAAAAAAA')->assertStatus(404);
        $this->client->get('/proxy/image?u=' . $query['u'])->assertStatus(404);
        $this->client->get('/proxy/image')->assertStatus(404);
        self::assertSame([], $this->images->fetched);
    }

    public function testFailuresAreRememberedForTenMinutes(): void
    {
        $missing = $this->proxyUrl('https://img.example.org/gone.png');
        $this->client->get($missing)->assertStatus(404);
        $this->client->get($missing)->assertStatus(404);
        self::assertCount(1, $this->images->fetched);

        $this->clock->advance(Duration::fromMinutes(11));
        $this->images->responses['https://img.example.org/gone.png'] = new RemoteImage('image/png', self::png(10));
        $this->client->get($missing)->assertOk();
        self::assertCount(2, $this->images->fetched);
    }

    public function testImagesAreFetchedAgainAfterAWeekAndKeptIfTheSiteFails(): void
    {
        $proxied = $this->proxyUrl(self::CAT);
        $this->client->get($proxied)->assertOk();

        $this->clock->advance(Duration::fromHours(24 * 8));
        $this->images->responses[self::CAT] = new ImageProxyException('Down.', 504);
        self::assertSame(self::png(), $this->client->get($proxied)->assertOk()->body());
        // Not asked again right away.
        $this->client->get($proxied)->assertOk();
        self::assertCount(2, $this->images->fetched);

        $this->clock->advance(Duration::fromMinutes(11));
        $this->images->responses[self::CAT] = new RemoteImage('image/png', self::png(30));
        self::assertSame(self::png(30), $this->client->get($proxied)->assertOk()->body());
    }

    public function testEachVisitorMayMakeTheBoardFetchOnlySoManyImages(): void
    {
        for ($i = 0; $i < ImageProxy::FETCHES_PER_WINDOW; $i++) {
            $this->client->get($this->proxyUrl("https://img.example.org/{$i}.png"));
        }
        $refused = $this->client->get($this->proxyUrl('https://img.example.org/one-more.png'))->assertStatus(429);
        self::assertGreaterThan(0, (int) $refused->header('Retry-After'));
        self::assertCount(ImageProxy::FETCHES_PER_WINDOW, $this->images->fetched);
        // Images the board already has still come.
        $this->client->get($this->proxyUrl('https://img.example.org/0.png'))->assertStatus(404);
    }

    public function testWithConsentReadersLoadImagesThemselves(): void
    {
        $thread = $this->threadWithImage();
        $this->app()->container->get(Settings::class)->save(['external_images' => 'consent']);
        $page = $this->client->get($thread)->assertOk();
        $page->assertSee('<span class="ext-image" data-image="https://img.example.org/cat.png" data-image-host="img.example.org" data-image-alt="A cat"><a href="https://img.example.org/cat.png"');
        $page->assertDontSee('/proxy/image');
        self::assertStringContainsString("img-src 'self' https: data: blob:", (string) $page->header('Content-Security-Policy'));
        // The board fetches nothing in this mode.
        $this->client->get($this->proxyUrl(self::CAT))->assertStatus(404);
        self::assertSame([], $this->images->fetched);
    }

    public function testAsLinksNothingIsLoaded(): void
    {
        $thread = $this->threadWithImage();
        $this->app()->container->get(Settings::class)->save(['external_images' => 'links']);
        $page = $this->client->get($thread)->assertOk();
        $page->assertSee('<a href="https://img.example.org/cat.png" rel="nofollow ugc noopener">A cat</a>');
        $page->assertDontSee('<img src="/proxy/image');
        self::assertMatchesRegularExpression("/img-src 'self' data: blob:(;|$)/", (string) $page->header('Content-Security-Policy'));
    }

    public function testMessagesRenderedBeforeAreRenderedAgain(): void
    {
        $thread = $this->threadWithImage();
        $id = (int) explode('/', $thread)[2];
        static::$db->execute(
            'UPDATE posts SET message_html = ?, render_version = 3 WHERE thread_id = ?',
            ['<p><img src="https://img.example.org/cat.png" alt="A cat"></p>', $id],
        );
        $this->client->get($thread)->assertOk()->assertSee('/proxy/image?u=')->assertDontSee('src="https://img.example.org');
        self::assertSame($this->app()->container->get(MessageRenderer::class)->version(), (int) $this->scalar('SELECT render_version FROM posts WHERE thread_id = ?', [$id]));
    }

    public function testTermsWithImagesAreRenderedAgainToo(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/legal/terms', ['terms_body' => "Our terms\n\n![Seal](https://img.example.org/seal.png)", 'require_acceptance' => '0'])->assertRedirect();
        static::$db->execute("UPDATE legal_documents SET body_html = '<p><img src=\"https://img.example.org/seal.png\" alt=\"Seal\"></p>', render_version = 0 WHERE kind = 'terms'");
        $this->cache->clear();
        $this->client->get('/help/terms')->assertOk()->assertSee('/proxy/image?u=')->assertDontSee('src="https://img.example.org');
        self::assertSame($this->app()->container->get(MessageRenderer::class)->version(), (int) $this->scalar("SELECT render_version FROM legal_documents WHERE kind = 'terms'"));
    }

    public function testTheSystemPageShowsWhatTheProxyKeeps(): void
    {
        $this->client->get($this->proxyUrl(self::CAT))->assertOk();
        $this->adminClient()->get('/admin/system')->assertOk()->assertSee('Images from other sites')->assertSee('1 image');
    }

    public function testOldImagesLeaveTheCache(): void
    {
        $this->client->get($this->proxyUrl(self::CAT))->assertOk();
        $cache = $this->app()->container->get(ImageProxyCache::class);
        self::assertSame(1, $cache->usage()['images']);
        self::assertSame(0, $cache->prune(force: true));

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::imageCacheDirectory(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            touch($file->getPathname(), 1_800_000_000 - 31 * 86400);
        }
        // The image, what is known about it, and its lock.
        self::assertSame(3, $cache->prune(force: true));
        self::assertSame(0, $cache->usage()['images']);
    }
}
