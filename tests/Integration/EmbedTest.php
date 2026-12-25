<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Media\EmbedSites;
use Inferno\Media\RemoteImage;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;

/**
 * Media embeds: the page carries the link and a placeholder, and the
 * security policy allows frames only from the sites the board offers.
 */
final class EmbedTest extends ForumTestCase
{
    private const string VIDEO = '9db9f3f1-9b54-44ed-9e91-461d262d2205';

    /** @param array<string, string|int|bool> $values */
    private function set(array $values): void
    {
        $this->app()->container->get(Settings::class)->save($values);
    }

    public function testMediaLinksArriveAsPlaceholdersWithAMatchingPolicy(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Great talk', "Worth watching:\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ&t=30");
        $page = $this->newClient()->get("/threads/{$thread}/great-talk")->assertOk();
        self::assertMatchesRegularExpression('~<figure class="embed" data-embed="youtube" data-embed-id="dQw4w9WgXcQ" data-embed-start="30"><img src="/media/posters/youtube/dQw4w9WgXcQ\?s=[^"]+" alt="" [^>]*><a href=~', $page->body());
        $page->assertDontSee('<iframe');
        self::assertStringContainsString(
            'frame-src https://www.youtube-nocookie.com https://player.vimeo.com https://player.twitch.tv https://clips.twitch.tv https://open.spotify.com https://w.soundcloud.com;',
            (string) $page->header('content-security-policy'),
        );
    }

    public function testASiteTheBoardLeavesOutGetsNoPlayer(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Great talk', "https://youtu.be/dQw4w9WgXcQ\n\nhttps://vimeo.com/76979871\n\n[Listen](https://soundcloud.com/forss/flickermood)");
        $this->set(['media_embeds' => "vimeo\nnonsense"]);
        $page = $this->newClient()->get("/threads/{$thread}/great-talk")->assertOk();
        // The message was not written again: what readers see follows the settings.
        $page->assertSee('<p data-link-card><a href="https://youtu.be/dQw4w9WgXcQ"');
        $page->assertSee('<figure class="embed" data-embed="vimeo" data-embed-id="76979871">');
        $page->assertSee('<p><a href="https://soundcloud.com/forss/flickermood"');
        self::assertStringContainsString('frame-src https://player.vimeo.com;', (string) $page->header('content-security-policy'));

        $this->set(['media_embeds' => '']);
        $off = $this->newClient()->get("/threads/{$thread}/great-talk")->assertOk();
        $off->assertDontSee('data-embed');
        self::assertStringContainsString("frame-src 'none'", (string) $off->header('content-security-policy'));
    }

    public function testPeertubeServersAreNamedByTheBoard(): void
    {
        $link = 'https://tube.example/w/' . self::VIDEO;
        $thread = $this->startThread($this->memberClient('Mira'), 'Free video', "Look:\n\n{$link}?start=10s");
        $this->newClient()->get("/threads/{$thread}/free-video")->assertOk()->assertSee('<p data-link-card><a href="' . $link)->assertDontSee('data-embed');

        $this->set(['peertube_servers' => "https://Tube.Example/about\nvideo.example.org"]);
        $page = $this->newClient()->get("/threads/{$thread}/free-video")->assertOk();
        $page->assertSee('<figure class="embed" data-embed="peertube" data-embed-id="tube.example/' . self::VIDEO . '" data-embed-start="10">');
        self::assertStringContainsString('frame-src https://tube.example https://video.example.org https://www.youtube-nocookie.com', (string) $page->header('content-security-policy'));

        // The server names the video's frame, which comes through the board.
        self::assertSame(1, preg_match('~<img src="(/media/posters/peertube/[^"]+)" alt=""~', $page->body(), $m));
        $poster = html_entity_decode($m[1]);
        $this->oembed->thumbnails['https://tube.example/videos/watch/' . self::VIDEO] = 'https://tube.example/lazy-static/thumbnails/a.jpg';
        ob_start();
        imagejpeg(imagecreatetruecolor(16, 9));
        $this->images->responses['https://tube.example/lazy-static/thumbnails/a.jpg'] = new RemoteImage('image/jpeg', (string) ob_get_clean());
        $this->client->get($poster)->assertOk();
        self::assertSame('https://tube.example/services/oembed', $this->oembed->asked[0][0]);

        // A server taken off the list is not asked any more, not even for videos in old messages.
        $this->set(['peertube_servers' => 'video.example.org']);
        $this->client->get($poster)->assertStatus(404);
    }

    public function testTheSettingsPageKeepsWhatAnAdministratorChose(): void
    {
        $admin = $this->adminClient();
        $page = $admin->get('/admin/settings')->assertOk();
        self::assertSame(count(EmbedSites::NAMES), preg_match_all('~name="media_embeds\[\]" value="[a-z]+" checked>~', $page->body()));

        $admin->post('/admin/settings', ['media_embeds' => ['spotify', 'youtube'], 'peertube_servers' => 'tube.example'])->assertRedirect('/admin/settings');
        $settings = $this->app()->container->get(Settings::class);
        self::assertSame(['youtube', 'spotify'], $settings->lines(Setting::MediaEmbeds));
        self::assertSame(['YouTube', 'Spotify', 'tube.example'], new EmbedSites($settings)->names());
        $admin->get('/admin/log')->assertOk()->assertSee('SoundCloud');

        // What is no server is said so, and leads nowhere.
        $admin->post('/admin/settings', ['media_embeds' => ['youtube'], 'peertube_servers' => "tube.example\nnot a server"])->assertRedirect('/admin/settings');
        $admin->get('/admin/settings')->assertOk()->assertSee('“not a server” is not the name of a server');
        self::assertSame(['YouTube', 'tube.example'], new EmbedSites($this->app()->container->get(Settings::class))->names());
        // Nothing ticked: no players at all.
        $admin->post('/admin/settings', ['peertube_servers' => ''])->assertRedirect('/admin/settings');
        self::assertSame([], new EmbedSites($this->app()->container->get(Settings::class))->frameSources());
    }

    public function testOnlyPlainHostNamesReachThePolicy(): void
    {
        foreach (['tube.example' => 'tube.example', 'https://tube.example/w/abc' => 'tube.example', 'TUBE.example' => 'tube.example', 'bücher.example' => 'xn--bcher-kva.example'] as $line => $host) {
            self::assertSame($host, EmbedSites::host($line), $line);
        }
        foreach (['', '*', '*.example', 'localhost', '192.0.2.1', '[::1]', 'tube.example:9000', "tube.example; script-src *", 'data:text/html,x', 'a b.example'] as $line) {
            self::assertSame('', EmbedSites::host($line), $line);
        }
    }
}
