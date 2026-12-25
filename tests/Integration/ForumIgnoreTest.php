<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Tests\Support\TestResponse;

final class ForumIgnoreTest extends ForumTestCase
{
    private const int INTRODUCTIONS = 3;

    public function testIgnoredForumsLeaveWhatsNewAndStayRead(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $miraId = (int) $this->scalar('SELECT id FROM users WHERE username = ?', ['Mira']);

        // Watching and ignoring exclude each other.
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread'])->assertRedirect();
        $this->follow($mira, '/forums/' . self::GENERAL)->assertSee('data-forum-ignore');
        $mira->post('/forums/' . self::GENERAL . '/ignore', ['ignore' => '1'])->assertRedirect();
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM node_ignores WHERE user_id = ? AND node_id = ?', [$miraId, self::GENERAL]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM node_watches WHERE user_id = ?', [$miraId]));
        $forum = $this->follow($mira, '/forums/' . self::GENERAL);
        $forum->assertSee('You ignore this forum');
        $forum->assertDontSee('popovertarget="forum-watch"');

        $this->pass();
        $quiet = $this->startThread($jonas, 'Ignored corner news', 'Something nobody asked for');
        $elsewhere = $this->startThread($jonas, 'Introductions are open', 'Say hello', self::INTRODUCTIONS);

        // What's new leaves the forum out, for her only.
        foreach (['', '?tab=posts'] as $tab) {
            $page = $mira->get('/whats-new' . $tab)->assertOk();
            $page->assertDontSee('Ignored corner news');
            $page->assertSee('Introductions are open');
            $jonas->get('/whats-new' . $tab)->assertOk()->assertSee('Ignored corner news');
        }

        // The index never shows the forum as unread, and says why.
        $row = self::nodeRow($mira->get('/')->assertOk(), self::GENERAL);
        self::assertStringContainsString('is-ignored', $row);
        self::assertStringNotContainsString('is-unread', $row);
        self::assertStringContainsString('is-unread', self::nodeRow($jonas->get('/')->assertOk(), self::GENERAL) . self::nodeRow($mira->get('/')->assertOk(), self::INTRODUCTIONS));

        // The forum itself still lists its threads for whoever opens it.
        $this->follow($mira, '/forums/' . self::GENERAL)->assertSee('Ignored corner news');
        self::assertGreaterThan(0, $elsewhere);
        self::assertGreaterThan(0, $quiet);
    }

    public function testNewThreadsInIgnoredForumsSendNoFollowerAlertsButMentionsArrive(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $miraId = (int) $this->scalar('SELECT id FROM users WHERE username = ?', ['Mira']);
        $jonasId = (int) $this->scalar('SELECT id FROM users WHERE username = ?', ['Jonas']);
        $mira->post('/members/' . $jonasId . '/follow', ['follow' => '1'])->assertRedirect();
        $mira->post('/forums/' . self::GENERAL . '/ignore', ['ignore' => '1'])->assertRedirect();

        $this->startThread($jonas, 'Followed but ignored', 'A new thread in an ignored forum');
        $this->startThread($jonas, 'Followed and welcome', 'A new thread elsewhere', self::INTRODUCTIONS);
        $this->startThread($jonas, 'Calling Mira here', 'Hello @Mira, what do you think?');
        $this->app()->terminate();

        $alerts = array_map(static fn (array $row): string => $row['alert_type'] . ':' . $row['title'], static::$db->select(
            "SELECT a.alert_type, t.title FROM alerts a JOIN threads t ON a.content_type = 'thread' AND t.id = a.content_id WHERE a.user_id = ?
             UNION ALL SELECT a.alert_type, t.title FROM alerts a JOIN posts p ON a.content_type = 'post' AND p.id = a.content_id JOIN threads t ON t.id = p.thread_id WHERE a.user_id = ?",
            [$miraId, $miraId],
        ));
        sort($alerts);
        self::assertSame(['followed_thread:Followed and welcome', 'mention:Calling Mira here'], $alerts);
    }

    public function testSubForumsAreIgnoredWithTheirParentAndTheAccountListsIgnoredForums(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/nodes/create', [
            'title' => 'Garden corner', 'description' => '', 'node_type' => 'forum', 'parent_id' => (string) self::GENERAL,
            'display_order' => '10', 'icon' => '', 'link_url' => '', 'forum_mode' => 'discussions', 'default_sort' => 'last_post',
            'allow_posting' => '1', 'count_messages' => '1',
        ])->assertRedirect('/admin/nodes');
        $child = (int) $this->scalar('SELECT id FROM nodes WHERE title = ?', ['Garden corner']);
        self::assertGreaterThan(0, $child);

        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post("/forums/{$child}/watch", ['notify_on' => 'message'])->assertRedirect();
        $mira->post('/forums/' . self::GENERAL . '/ignore', ['ignore' => '1'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM node_watches WHERE node_id = ?', [$child]), 'ignoring the parent stops watching its sub-forums');

        $this->startThread($jonas, 'Tomatoes in December', 'Still growing', $child);
        $mira->get('/whats-new')->assertOk()->assertDontSee('Tomatoes in December');
        $sub = $this->follow($mira, "/forums/{$child}");
        $sub->assertSee('You ignore this forum with');
        $sub->assertDontSee('popovertarget="forum-watch"');
        // Ignoring cannot be ended from the sub-forum, only where it was started.
        $mira->post("/forums/{$child}/ignore", ['ignore' => '0'])->assertRedirect();
        $mira->get('/whats-new')->assertOk()->assertDontSee('Tomatoes in December');

        // The account lists what she ignores, and ends it there too.
        $page = $mira->get('/account/watched')->assertOk();
        $page->assertSee('Ignored forums');
        $page->assertSee('General');
        $page->assertDontSee('Garden corner</a>');
        $mira->post('/forums/' . self::GENERAL . '/ignore', ['ignore' => '0', 'return' => '/account/watched'])->assertRedirect('/account/watched');
        $mira->get('/whats-new')->assertOk()->assertSee('Tomatoes in December');
        $mira->get('/account/watched')->assertOk()->assertDontSee('Ignored forums');

        // Guests have nothing to ignore; forums one cannot see cannot be ignored.
        $this->newClient()->post('/forums/' . self::GENERAL . '/ignore', ['ignore' => '1'])->assertRedirect('/login');
        $mira->post('/forums/999999/ignore', ['ignore' => '1'])->assertStatus(404);
    }

    public function testIgnoredForumsAreExportedAndGoWithTheAccount(): void
    {
        $mira = $this->memberClient('Mira');
        $miraId = (int) $this->scalar('SELECT id FROM users WHERE username = ?', ['Mira']);
        $mira->post('/forums/' . self::GENERAL . '/ignore', ['ignore' => '1'])->assertRedirect();

        $path = $this->app()->container->get(\Inferno\Privacy\DataExporter::class)->export($this->user($miraId));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        try {
            $ignored = json_decode((string) $zip->getFromName('ignored_forums.json'), true);
        } finally {
            $zip->close();
            unlink($path);
        }
        self::assertSame('General', substr((string) ($ignored[0]['forum'] ?? ''), 0, 7));

        $this->app()->container->get(\Inferno\Privacy\AccountEraser::class)->erase($this->user($miraId));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM node_ignores WHERE user_id = ?', [$miraId]));
    }

    private function follow(\Inferno\Tests\Support\TestClient $client, string $uri): TestResponse
    {
        return $client->follow($client->get($uri))->assertOk();
    }

    private static function nodeRow(TestResponse $response, int $nodeId): string
    {
        $html = $response->body();
        $link = strpos($html, 'href="/forums/' . $nodeId . '/');
        self::assertNotFalse($link, "forum {$nodeId} is listed");
        $start = strrpos(substr($html, 0, $link), '<li ');
        self::assertNotFalse($start);
        return substr($html, $start, $link - $start);
    }
}
