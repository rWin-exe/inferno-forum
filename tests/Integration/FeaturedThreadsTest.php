<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\User\SystemGroup;

/**
 * Threads the team features: above the forum list, on a page and in a feed
 * of their own, for those who may read them; and the board's start page.
 */
final class FeaturedThreadsTest extends ForumTestCase
{
    private const int OFF_TOPIC = 7;

    public function testTheTeamFeaturesAThreadWithAnExcerptAndEndsIt(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Our garden in spring', 'We planted tulips, roses and a small apple tree.');
        $admin = $this->adminClient();
        $admin->follow($admin->get("/threads/{$thread}"))->assertSee("/threads/{$thread}/feature")->assertSee('Feature thread');
        $admin->get("/threads/{$thread}/feature")->assertOk()->assertSee('name="excerpt"');

        $admin->post("/threads/{$thread}/feature", ['excerpt' => ''])->assertRedirect("/threads/{$thread}/");
        // Marked in the thread; its author is told; the thread and the log record it.
        $mira->follow($mira->get("/threads/{$thread}"))->assertSee('Featured</span>')->assertSee(' featured this thread');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'thread_featured' AND user_id = (SELECT id FROM users WHERE username = 'Mira')"));
        $mira->get('/alerts')->assertSee('Admin featured your thread “Our garden in spring”.');
        self::assertSame('thread_feature', $this->scalar('SELECT action FROM moderation_log WHERE content_id = ? ORDER BY id DESC', [$thread]));

        // Above the forum list, on its page and in its feed, with the start of the first post.
        $guest = $this->newClient();
        $guest->get('/')->assertOk()->assertSee('id="featured-heading"')->assertSee('Our garden in spring')->assertSee('We planted tulips')->assertSee('href="/featured"');
        $guest->get('/featured')->assertOk()->assertSee('Our garden in spring')->assertSee('href="/forums/5/general-discussion"');
        $feed = $guest->get('/feeds/featured.atom')->assertOk()->body();
        self::assertStringContainsString('<title>Our garden in spring</title>', $feed);
        self::assertStringContainsString('We planted tulips', $feed);

        // The team's own excerpt takes the place of the post; changing it alerts nobody again.
        $admin->post("/threads/{$thread}/feature", ['excerpt' => "Spring has come:\n tulips everywhere."])->assertRedirect();
        $guest->get('/featured')->assertSee('Spring has come: tulips everywhere.')->assertDontSee('We planted tulips');
        self::assertStringContainsString('Spring has come: tulips everywhere.', $guest->get('/feeds/featured.atom')->body());
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'thread_featured'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM thread_events WHERE thread_id = ? AND event = 'feature'", [$thread]));

        // Removing it takes it out everywhere.
        $admin->post("/threads/{$thread}/feature/remove")->assertRedirect("/threads/{$thread}/");
        $guest->get('/')->assertDontSee('id="featured-heading"');
        $guest->get('/featured')->assertSee('Nothing is featured yet');
        self::assertStringNotContainsString('Our garden in spring', $guest->get('/feeds/featured.atom')->body());
        self::assertSame('thread_unfeature', $this->scalar('SELECT action FROM moderation_log WHERE content_id = ? ORDER BY id DESC', [$thread]));
    }

    public function testOnlyWhoMayFeatureThreadsInTheForumDoesSo(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Please feature me', 'It would be nice.');
        $mira->follow($mira->get("/threads/{$thread}"))->assertDontSee("/threads/{$thread}/feature");
        $mira->get("/threads/{$thread}/feature")->assertStatus(403);
        $mira->post("/threads/{$thread}/feature", ['excerpt' => 'Me!'])->assertStatus(403);
        $mira->post("/threads/{$thread}/feature/remove")->assertStatus(403);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM featured_threads'));
        // Too long an excerpt is refused.
        $this->adminClient()->post("/threads/{$thread}/feature", ['excerpt' => str_repeat('x', 301)])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM featured_threads'));
    }

    public function testReadersSeeOnlyFeaturedThreadsTheyMayRead(): void
    {
        $admin = $this->adminClient();
        $hidden = $this->startThread($admin, 'Team retreat plans', 'Only for the team.', self::OFF_TOPIC);
        $this->pass();
        $open = $this->startThread($admin, 'Welcome to everyone', 'Say hello!');
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, self::OFF_TOPIC, ['forum.view' => PermissionValue::Deny]);
        $permissions->saveEntries(SystemGroup::Guest->value, self::OFF_TOPIC, ['forum.view' => PermissionValue::Deny]);
        $permissions->rebuildAll();
        $admin->post("/threads/{$hidden}/feature", ['excerpt' => ''])->assertRedirect();
        $admin->post("/threads/{$open}/feature", ['excerpt' => ''])->assertRedirect();

        $mira = $this->memberClient('Mira');
        $mira->get('/featured')->assertSee('Welcome to everyone')->assertDontSee('Team retreat plans');
        $mira->get('/')->assertSee('Welcome to everyone')->assertDontSee('Team retreat plans');
        self::assertStringNotContainsString('Team retreat plans', $this->newClient()->get('/feeds/featured.atom')->body());
        $admin->get('/featured')->assertSee('Team retreat plans')->assertSee('Welcome to everyone');
        // A deleted thread leaves the list.
        $admin->post("/threads/{$open}/moderate", ['action' => 'delete', 'reason' => 'Old'])->assertRedirect();
        $mira->get('/featured')->assertSee('Nothing is featured yet');
    }

    public function testMergingCarriesItAndPurgingRemovesIt(): void
    {
        $admin = $this->adminClient();
        $kept = $this->startThread($admin, 'Photo contest results', 'And the winner is…');
        $this->pass();
        $merged = $this->startThread($admin, 'Photo contest entries', 'Post your photos.');
        $admin->post("/threads/{$merged}/feature", ['excerpt' => 'Our yearly contest.'])->assertRedirect();
        $confirm = $admin->post('/mod/threads', ['ids' => [$kept, $merged], 'action' => 'merge'])->location();
        $admin->post($confirm, ['target' => (string) $kept])->assertRedirect("/threads/{$kept}/");
        self::assertSame('Our yearly contest.', $this->scalar('SELECT excerpt FROM featured_threads WHERE thread_id = ?', [$kept]));
        $admin->post("/threads/{$kept}/moderate", ['action' => 'delete', 'hard' => '1'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM featured_threads'));
    }

    public function testTheStartPageCanBeTheLatestOrTheFeaturedThreads(): void
    {
        $guest = $this->newClient();
        // By default the forum list is the start page, and /forums leads there.
        $guest->get('/')->assertOk()->assertSee('<title>Forums');
        $guest->get('/forums')->assertRedirect('/');

        $this->settings()->save(['start_page' => 'latest']);
        $admin = $this->adminClient();
        $this->startThread($admin, 'Fresh news today', 'Hot off the press.');
        $home = $guest->get('/')->assertOk()->assertSee('<title>What’s new')->assertSee('Fresh news today');
        // Forums lead to the forum list, which has its own address now.
        $home->assertSee('href="/forums"');
        $guest->get('/forums')->assertOk()->assertSee('<title>Forums')->assertSee('General Discussion');
        self::assertStringContainsString('/forums</loc>', $guest->get('/sitemaps/forums.xml')->body());

        // Featured threads, while there are any; the forum list until then.
        $this->settings()->save(['start_page' => 'featured']);
        $guest->get('/')->assertSee('<title>Forums');
        $thread = (int) $this->scalar("SELECT id FROM threads WHERE title = 'Fresh news today'");
        $admin->post("/threads/{$thread}/feature", ['excerpt' => ''])->assertRedirect();
        $guest->get('/')->assertSee('<title>Featured')->assertSee('Fresh news today');
    }

    private function settings(): Settings
    {
        return $this->app()->container->get(Settings::class);
    }
}
