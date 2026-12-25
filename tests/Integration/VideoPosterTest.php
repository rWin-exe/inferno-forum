<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Media\ImageProxy;
use Inferno\Media\RemoteImage;
use Inferno\Media\VideoPosters;
use Inferno\Security\IpAddress;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Settings;
use Time\Duration;

/**
 * Preview frames of videos in messages: served by the board
 * through the image proxy at addresses it signed, so readers see the frame
 * before they agree to load the player, and their browsers contact nobody
 * else for it.
 */
final class VideoPosterTest extends ForumTestCase
{
    private const string YOUTUBE_FRAME = 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg';
    private const string VIMEO_PAGE = 'https://vimeo.com/76979871';
    private const string VIMEO_FRAME = 'https://i.vimeocdn.com/video/452001751-8216e0571c.jpg?mw=640';

    protected function setUp(): void
    {
        parent::setUp();
        self::removeImageCache();
    }

    protected function tearDown(): void
    {
        self::removeImageCache();
        parent::tearDown();
    }

    private static function jpeg(int $red = 200): string
    {
        $image = imagecreatetruecolor(16, 9);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $red, 40, 40));
        ob_start();
        imagejpeg($image);
        return (string) ob_get_clean();
    }

    /** The thread page and the address of the one preview frame on it. */
    private function posterOf(string $link): string
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Worth watching', "Have a look:\n\n{$link}");
        $page = $this->newClient()->get("/threads/{$thread}/worth-watching")->assertOk();
        self::assertSame(1, preg_match('~<img src="(/media/posters/[^"]+)" alt="" width="640" height="360" loading="lazy" decoding="async"><a href=~', $page->body(), $match), 'No preview frame on the page.');
        // The browser loads the frame from the board only.
        self::assertMatchesRegularExpression("/img-src 'self' data: blob:(;|$)/", (string) $page->header('Content-Security-Policy'));
        return html_entity_decode($match[1]);
    }

    public function testYoutubeFramesComeThroughTheBoard(): void
    {
        $this->images->responses[self::YOUTUBE_FRAME] = new RemoteImage('image/jpeg', self::jpeg());
        $poster = $this->posterOf('https://www.youtube.com/watch?v=dQw4w9WgXcQ');
        self::assertStringStartsWith('/media/posters/youtube/dQw4w9WgXcQ?s=', $poster);

        $image = $this->client->get($poster)->assertOk();
        self::assertSame(self::jpeg(), $image->body());
        self::assertSame('image/jpeg', $image->header('Content-Type'));
        self::assertSame('nosniff', $image->header('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $image->header('Content-Security-Policy'));
        self::assertSame([self::YOUTUBE_FRAME], $this->images->fetched);

        // Kept like any image from another site, and not modified for browsers that have it.
        $this->newClient()->get($poster)->assertOk();
        $this->client->get($poster, ['If-None-Match' => (string) $image->header('ETag')])->assertStatus(304);
        self::assertCount(1, $this->images->fetched);
        // YouTube names its frames itself; nobody is asked.
        self::assertSame([], $this->oembed->asked);
    }

    public function testOnlyAddressesTheBoardSignedAreServed(): void
    {
        $posters = $this->app()->container->get(VideoPosters::class);
        $signed = (string) $posters->url('youtube', 'dQw4w9WgXcQ');
        parse_str((string) parse_url($signed, PHP_URL_QUERY), $query);

        $this->client->get('/media/posters/youtube/aaaaaaaaaaa?s=' . $query['s'])->assertStatus(404);
        $this->client->get('/media/posters/vimeo/76979871?s=' . $query['s'])->assertStatus(404);
        $this->client->get('/media/posters/youtube/dQw4w9WgXcQ?s=AAAAAAAAAAAAAAAAAAAAAA')->assertStatus(404);
        $this->client->get('/media/posters/youtube/dQw4w9WgXcQ')->assertStatus(404);
        self::assertSame([], $this->images->fetched);

        // Nothing to sign for audio or for ids no video site uses.
        self::assertNull($posters->url('spotify', 'track/4uLU6hMCjMI75M1A2tKUQC'));
        self::assertNull($posters->url('youtube', 'too-short'));
        self::assertNull($posters->url('vimeo', 'staffpicks'));
        self::assertNull($posters->url('vimeo', '76979871/likes'));
    }

    public function testAnUnlistedVimeoVideoIsAskedForWithItsKey(): void
    {
        $this->oembed->thumbnails[self::VIMEO_PAGE . '/913062c8ff'] = self::VIMEO_FRAME;
        $this->images->responses[self::VIMEO_FRAME] = new RemoteImage('image/jpeg', self::jpeg(90));
        $poster = $this->posterOf(self::VIMEO_PAGE . '/913062c8ff');
        self::assertStringStartsWith('/media/posters/vimeo/76979871-913062c8ff?s=', $poster);
        self::assertSame(self::jpeg(90), $this->client->get($poster)->assertOk()->body());
        self::assertSame([[VideoPosters::VIMEO_OEMBED, self::VIMEO_PAGE . '/913062c8ff']], $this->oembed->asked);
    }

    public function testVimeoIsAskedForItsFrameOnce(): void
    {
        $this->oembed->thumbnails[self::VIMEO_PAGE] = self::VIMEO_FRAME;
        $this->images->responses[self::VIMEO_FRAME] = new RemoteImage('image/jpeg', self::jpeg(90));
        $poster = $this->posterOf(self::VIMEO_PAGE);
        self::assertStringStartsWith('/media/posters/vimeo/76979871?s=', $poster);

        self::assertSame(self::jpeg(90), $this->client->get($poster)->assertOk()->body());
        self::assertSame([[VideoPosters::VIMEO_OEMBED, self::VIMEO_PAGE]], $this->oembed->asked);
        self::assertSame([self::VIMEO_FRAME], $this->images->fetched);

        // The answer is kept for a week; the image stays in the proxy's cache.
        $this->clock->advance(Duration::fromHours(24 * 6));
        $this->newClient()->get($poster)->assertOk();
        self::assertCount(1, $this->oembed->asked);
        self::assertCount(1, $this->images->fetched);
    }

    public function testFramesVimeoKeepsElsewhereAreNotFetched(): void
    {
        $this->oembed->thumbnails[self::VIMEO_PAGE] = 'https://images.example.org/frame.jpg';
        $poster = $this->posterOf(self::VIMEO_PAGE);
        $this->client->get($poster)->assertStatus(404);
        // A video without a frame is not asked about again for six hours.
        $this->client->get($poster)->assertStatus(404);
        self::assertCount(1, $this->oembed->asked);
        self::assertSame([], $this->images->fetched);

        $this->clock->advance(Duration::fromHours(7));
        $this->oembed->thumbnails[self::VIMEO_PAGE] = self::VIMEO_FRAME;
        $this->images->responses[self::VIMEO_FRAME] = new RemoteImage('image/jpeg', self::jpeg());
        $this->client->get($poster)->assertOk();
        self::assertCount(2, $this->oembed->asked);
    }

    public function testAskingVimeoCountsTowardsTheVisitorsLimit(): void
    {
        $poster = (string) $this->app()->container->get(VideoPosters::class)->url('vimeo', '76979871');
        $limiter = $this->app()->container->get(RateLimiter::class);
        for ($i = 0; $i < ImageProxy::FETCHES_PER_WINDOW; $i++) {
            $limiter->hit(RateLimiter::bucket('image-proxy', IpAddress::subnet('127.0.0.1')), ImageProxy::FETCHES_PER_WINDOW, Duration::fromMinutes(10));
        }
        $refused = $this->client->get($poster)->assertStatus(429);
        self::assertGreaterThan(0, (int) $refused->header('Retry-After'));
        self::assertSame([], $this->oembed->asked);
    }

    public function testWithConsentOrAsLinksNoFrameIsShownOrServed(): void
    {
        $this->images->responses[self::YOUTUBE_FRAME] = new RemoteImage('image/jpeg', self::jpeg());
        $thread = $this->startThread($this->memberClient('Mira'), 'Worth watching', "Have a look:\n\nhttps://youtu.be/dQw4w9WgXcQ");
        $poster = (string) $this->app()->container->get(VideoPosters::class)->url('youtube', 'dQw4w9WgXcQ');
        foreach (['consent', 'links'] as $mode) {
            $this->app()->container->get(Settings::class)->save(['external_images' => $mode]);
            $page = $this->newClient()->get("/threads/{$thread}/worth-watching")->assertOk();
            $page->assertSee('<figure class="embed" data-embed="youtube" data-embed-id="dQw4w9WgXcQ"><a href=');
            $page->assertDontSee('/media/posters/');
            $this->client->get($poster)->assertStatus(404);
        }
        self::assertSame([], $this->images->fetched);
    }
}
