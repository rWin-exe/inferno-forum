<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Settings\Settings;

/**
 * Feeds, the sitemap, robots.txt and structured data: they show what guests
 * may see, whoever asks, and never anything more.
 */
final class DiscoveryTest extends ForumTestCase
{
    private const int OFF_TOPIC = 7;

    public function testAtomFeedsListPublicThreads(): void
    {
        $mira = $this->memberClient('Mira');
        $this->startThread($mira, 'Public news', 'Everyone may *read* this.');
        $this->startThread($mira, 'Members only talk', 'Hidden from guests', self::OFF_TOPIC);
        $this->hideFromGuests(self::OFF_TOPIC);

        $feed = $this->newClient()->get('/feeds/threads.atom')->assertOk();
        self::assertSame('application/atom+xml; charset=utf-8', $feed->header('content-type'));
        $xml = simplexml_load_string($feed->body());
        self::assertNotFalse($xml);
        $xml->registerXPathNamespace('a', 'http://www.w3.org/2005/Atom');
        self::assertSame(['Public news'], array_map('strval', $xml->xpath('//a:entry/a:title') ?: []));
        self::assertSame('Everyone may read this.', (string) ($xml->xpath('//a:entry/a:summary')[0] ?? ''));
        self::assertSame('Mira', (string) ($xml->xpath('//a:entry/a:author/a:name')[0] ?? ''));
        self::assertStringStartsWith('http://localhost/threads/', (string) ($xml->xpath('//a:entry/a:id')[0] ?? ''));

        $etag = (string) $feed->header('etag');
        $this->newClient()->get('/feeds/threads.atom', ['If-None-Match' => $etag])->assertStatus(304);

        $this->newClient()->get('/forums/' . self::GENERAL . '/threads.atom')->assertOk()->assertSee('Public news');
        // Feeds show what guests see, even to the administrator.
        $this->adminClient()->get('/forums/' . self::OFF_TOPIC . '/threads.atom')->assertStatus(404);
        $this->adminClient()->get('/feeds/threads.atom')->assertDontSee('Members only talk');

        $this->newClient()->get('/')->assertSee('<link rel="alternate" type="application/atom+xml"');
    }

    public function testTagFeedsListPublicThreadsWithTheTag(): void
    {
        $mira = $this->memberClient('Mira');
        $tagged = $this->startThread($mira, 'Tagged news', 'About *kittens*.');
        $this->startThread($mira, 'Untagged news', 'Nothing to see.');
        $hidden = $this->startThread($mira, 'Members only kittens', 'Hidden from guests', self::OFF_TOPIC);
        $this->hideFromGuests(self::OFF_TOPIC);
        foreach ([$tagged, $hidden] as $thread) {
            $mira->post("/threads/{$thread}/tags", ['tags' => 'kittens'])->assertRedirect();
        }
        $tagId = (int) $this->scalar("SELECT id FROM tags WHERE name = 'kittens'");

        $feed = $this->newClient()->get("/tags/{$tagId}/threads.atom")->assertOk();
        self::assertSame('application/atom+xml; charset=utf-8', $feed->header('content-type'));
        $xml = simplexml_load_string($feed->body());
        self::assertNotFalse($xml);
        $xml->registerXPathNamespace('a', 'http://www.w3.org/2005/Atom');
        self::assertSame(['Tagged news'], array_map('strval', $xml->xpath('//a:entry/a:title') ?: []));
        self::assertSame('Threads tagged “kittens” · Test Board', (string) ($xml->xpath('/a:feed/a:title')[0] ?? ''));
        self::assertStringEndsWith("/tags/{$tagId}/kittens", (string) ($xml->xpath('/a:feed/a:link[@rel="alternate"]/@href')[0] ?? ''));
        $this->newClient()->get("/tags/{$tagId}/threads.atom", ['If-None-Match' => (string) $feed->header('etag')])->assertStatus(304);

        $page = $this->newClient()->get("/tags/{$tagId}/kittens")->assertOk();
        $page->assertSee('<link rel="alternate" type="application/atom+xml" title="New threads (Atom feed)" href="http://localhost/tags/' . $tagId . '/threads.atom">');

        // Only on hidden threads: no feed and no feed link, even for the administrator.
        $mira->post("/threads/{$tagged}/tags", ['tags' => ''])->assertRedirect();
        $this->newClient()->get("/tags/{$tagId}/threads.atom")->assertStatus(404);
        $this->adminClient()->get("/tags/{$tagId}/threads.atom")->assertStatus(404);
        $this->adminClient()->get("/tags/{$tagId}/kittens")->assertOk()->assertDontSee('application/atom+xml');
        $this->newClient()->get('/tags/999999/threads.atom')->assertStatus(404);
    }

    public function testTheSitemapListsPublicForumsAndThreads(): void
    {
        $mira = $this->memberClient('Mira');
        $public = $this->startThread($mira, 'Findable thread');
        $hidden = $this->startThread($mira, 'Unfindable thread', 'Hidden', self::OFF_TOPIC);
        $this->hideFromGuests(self::OFF_TOPIC);

        $index = $this->newClient()->get('/sitemap.xml')->assertOk();
        $index->assertSee('<loc>http://localhost/sitemaps/forums.xml</loc>')->assertSee('<loc>http://localhost/sitemaps/threads-1.xml</loc>');
        $this->newClient()->get('/sitemaps/forums.xml')->assertOk()
            ->assertSee('<loc>http://localhost/forums/' . self::GENERAL . '/general-discussion</loc>')
            ->assertDontSee('/forums/' . self::OFF_TOPIC . '/');
        $threads = $this->newClient()->get('/sitemaps/threads-1.xml')->assertOk();
        $threads->assertSee("<loc>http://localhost/threads/{$public}/findable-thread</loc>")->assertSee('<lastmod>');
        $threads->assertDontSee("/threads/{$hidden}/");
        $this->newClient()->get('/sitemaps/threads-2.xml')->assertStatus(404);
    }

    public function testRobotsTxtFollowsTheBoardsVisibility(): void
    {
        $robots = $this->newClient()->get('/robots.txt')->assertOk();
        $robots->assertSee('Disallow: /account')->assertSee('Disallow: /admin')->assertSee('Sitemap: http://localhost/sitemap.xml');
        self::assertNull($robots->header('set-cookie'), 'Public responses carry no cookies.');
        self::assertNull($this->newClient()->get('/feeds/threads.atom')->header('set-cookie'));

        $this->app()->container->get(Settings::class)->save(['board_closed' => true]);
        $this->newClient()->get('/robots.txt')->assertOk()->assertSee('Disallow: /')->assertDontSee('Sitemap:');

        $this->app()->container->get(Settings::class)->save(['board_closed' => false]);
        static::$db->upsert('permission_entries', ['group_id' => 1, 'node_id' => 0, 'permission' => 'general.view', 'value' => 3], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $this->newClient()->get('/robots.txt')->assertOk()->assertSee('Disallow: /');
        self::assertNotSame(200, $this->newClient()->get('/sitemap.xml')->status());
        self::assertNotSame(200, $this->newClient()->get('/feeds/threads.atom')->status());
    }

    public function testThreadPagesDescribeThemselves(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Tips </script><script>alert(1)</script>', 'Use **short** passphrases.');
        $this->reply($this->memberClient('Jonas'), $thread, 'Or a password manager.');

        $page = $this->newClient()->get("/threads/{$thread}")->assertStatus(301);
        $page = $this->newClient()->get((string) $page->location())->assertOk();
        $page->assertSee('<meta name="description" content="Use short passphrases.">')->assertSee('<meta property="og:type" content="article">');
        $page->assertDontSee('</script><script>alert(1)');

        preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $page->body(), $m);
        $data = json_decode($m[1] ?? '', true);
        self::assertIsArray($data);
        [$posting, $breadcrumbs] = $data['@graph'];
        self::assertSame('DiscussionForumPosting', $posting['@type']);
        self::assertSame('Tips </script><script>alert(1)</script>', $posting['headline']);
        self::assertSame('Mira', $posting['author']['name']);
        self::assertSame('Use short passphrases.', $posting['text']);
        self::assertSame(1, $posting['interactionStatistic']['userInteractionCount']);
        self::assertSame(['Or a password manager.'], array_column($posting['comment'], 'text'));
        self::assertSame('BreadcrumbList', $breadcrumbs['@type']);
        self::assertSame(['General Discussion', 'Tips </script><script>alert(1)</script>'], array_slice(array_column($breadcrumbs['itemListElement'], 'name'), -2));
    }

    private function hideFromGuests(int $nodeId): void
    {
        static::$db->upsert('permission_entries', ['group_id' => 1, 'node_id' => $nodeId, 'permission' => 'forum.view', 'value' => 3], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
    }
}
