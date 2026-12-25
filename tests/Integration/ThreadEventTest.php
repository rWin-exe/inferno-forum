<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\System\BackgroundTasks;
use Inferno\User\SystemGroup;
use Time\Duration;

final class ThreadEventTest extends ForumTestCase
{
    private const int OFF_TOPIC = 7;
    public function testLockingPinningAndMovingShowWhereTheyHappened(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Sunday hike', 'Who is coming along?');
        $this->reply($jonas, $thread, 'Count me in, as long as it stays dry.');
        $admin = $this->adminClient();
        $admin->post("/threads/{$thread}/moderate", ['action' => 'lock'])->assertRedirect();
        // Asking again changes nothing, so there is nothing more to tell.
        $admin->post("/threads/{$thread}/moderate", ['action' => 'lock'])->assertRedirect();
        $this->clock->advance(Duration::fromMinutes(5));
        $admin->post("/threads/{$thread}/moderate", ['action' => 'unlock'])->assertRedirect();
        $this->reply($jonas, $thread, 'Forecast says sunshine.');
        $admin->post("/threads/{$thread}/moderate", ['action' => 'stick'])->assertRedirect();
        $admin->post("/threads/{$thread}/moderate", ['action' => 'move', 'node_id' => (string) self::OFF_TOPIC])->assertRedirect();

        self::assertSame(['lock', 'unlock', 'stick', 'move'], static::$db->column('SELECT event FROM thread_events WHERE thread_id = ? ORDER BY id', [$thread]));
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'thread_lock'"), 'The log keeps every request.');

        $page = $this->newClient()->get($this->threadPath($thread))->assertOk()
            ->assertSee('Admin</a> locked this thread', false)
            ->assertSee('Admin</a> unlocked this thread', false)
            ->assertSee('Admin</a> pinned this thread', false)
            ->assertSee('moved this thread from <a href="/forums/5/general-discussion">General Discussion</a> to <a href="/forums/7/off-topic">Off-Topic</a>', false)
            ->body();
        $list = (int) strpos($page, 'data-post-list');
        $order = array_map(static fn (string $needle): int|false => strpos($page, $needle, $list), [
            'Count me in, as long as it stays dry.', '> locked this thread', '> unlocked this thread', 'Forecast says sunshine.', '> pinned this thread', '> moved this thread',
        ]);
        self::assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order, 'Events stand between the posts in the order things happened.');
    }

    public function testTheBoardCanKeepModeratorsAnonymous(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Rules for the photo contest');
        $this->createMember('Moritz', 'Member-pass-6-x', SystemGroup::Moderator->value);
        $moritz = $this->newClient();
        $moritz->login('Moritz', 'Member-pass-6-x')->assertRedirect('/');
        $moritz->post("/threads/{$thread}/moderate", ['action' => 'stick'])->assertRedirect();

        $this->app()->container->get(Settings::class)->save(['thread_event_names' => false]);
        $mira->get($this->threadPath($thread))->assertSee('A moderator pinned this thread')->assertDontSee('Moritz</a> pinned');
        // Moderators still see who it was.
        $moritz->get($this->threadPath($thread))->assertSee('Moritz</a> pinned this thread', false);
        $this->newClient()->get($this->threadPath($thread), ['Accept-Language' => 'de'])->assertSee('Die Moderation hat dieses Thema angepinnt');

        // An erased account is no one to name either.
        $this->app()->container->get(Settings::class)->save(['thread_event_names' => true]);
        static::$db->update('thread_events', ['user_id' => 0], ['thread_id' => $thread]);
        $moritz->get($this->threadPath($thread))->assertSee('A moderator pinned this thread');
    }

    public function testAModeratorsRenameKeepsTheOldTitleAmongModerators(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Hikng boots for beginers');
        // A starter polishing their own title is no event.
        $mira->post("/threads/{$thread}/moderate", ['action' => 'rename', 'title' => 'Hiking boots for beginers'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_events'));

        $admin = $this->adminClient();
        $admin->post("/threads/{$thread}/moderate", ['action' => 'rename', 'title' => 'Boots & <b>shoes</b> for beginners'])->assertRedirect();
        self::assertSame(['rename'], static::$db->column('SELECT event FROM thread_events'));

        $mira->get($this->threadPath($thread))->assertOk()
            ->assertSee('changed the title to “Boots &amp; &lt;b&gt;shoes&lt;/b&gt; for beginners”', false)
            ->assertDontSee('Hiking boots for beginers')
            ->assertDontSee('<b>shoes</b>', false);
        $admin->get($this->threadPath($thread))
            ->assertSee('changed the title from “Hiking boots for beginers” to “Boots &amp; &lt;b&gt;shoes&lt;/b&gt; for beginners”', false);

        // A new title given while editing the first post counts the same.
        $first = (int) $this->thread($thread)['first_post_id'];
        $admin->postJson("/posts/{$first}/edit", ['message' => 'First post body', 'title' => 'Boots for beginners'])->assertOk();
        self::assertSame(['rename', 'rename'], static::$db->column('SELECT event FROM thread_events ORDER BY id'));
        $mira->get($this->threadPath($thread))->assertSee('changed the title to “Boots for beginners”');
    }

    public function testMergesSplitsAndMovedPostsSayWhereThePostsWent(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $kept = $this->startThread($mira, 'Printer jams', 'My printer jams every time.');
        $duplicate = $this->startThread($jonas, 'Printer jam again', 'Same problem with my printer.');
        $deleted = $this->startThread($jonas, 'Printer drama', 'Ranting about printers.');
        $admin = $this->adminClient();
        $admin->post("/threads/{$deleted}/moderate", ['action' => 'delete', 'reason' => 'Rant'])->assertRedirect();

        $confirm = $admin->post('/mod/threads', ['ids' => [$kept, $duplicate, $deleted], 'action' => 'merge'])->location();
        $admin->post($confirm, ['target' => (string) $kept])->assertRedirect("/threads/{$kept}/");
        // Readers learn of the thread they could see, moderators of both.
        $mira->get($this->threadPath($kept))->assertSee('merged another thread into this one: “Printer jam again”')->assertDontSee('Printer drama');
        $admin->get($this->threadPath($kept))->assertSee('merged 2 other threads into this one: “Printer jam again”, “Printer drama”');

        // Splitting: the new thread begins by telling where it came from.
        $offTopic = $this->reply($jonas, $kept, 'Unrelated: anyone up for a hike on Sunday?');
        $answer = $this->reply($mira, $kept, 'Count me in for Sunday!');
        $confirm = $admin->post('/mod/posts', ['thread' => (string) $kept, 'ids' => [$offTopic, $answer], 'action' => 'move'])->location();
        $response = $admin->post($confirm, ['destination' => 'new', 'title' => 'Sunday hike', 'node_id' => (string) self::OFF_TOPIC]);
        preg_match('~/threads/(\d+)/sunday-hike~', $response->assertRedirect('/threads/')->location(), $m);
        $split = (int) ($m[1] ?? 0);

        $body = $mira->get($this->threadPath($split))->assertOk()
            ->assertSee('split this thread off from <a href="/threads/' . $kept . '/printer-jams">“Printer jams”</a>', false)
            ->body();
        $list = (int) strpos($body, 'data-post-list');
        self::assertLessThan(strpos($body, 'Unrelated: anyone up for a hike', $list), strpos($body, 'split this thread off', $list), 'The split opens the thread.');
        $mira->get($this->threadPath($kept))->assertSee('split 2 posts off into a new thread: <a href="/threads/' . $split . '/sunday-hike">“Sunday hike”</a>', false);

        // Moving a deleted post: readers are told nothing, moderators see it counted.
        $stray = $this->reply($jonas, $split, 'Wrong thread, sorry.');
        $admin->post("/posts/{$stray}/delete", ['reason' => 'Misplaced'])->assertRedirect();
        $confirm = $admin->post('/mod/posts', ['thread' => (string) $split, 'ids' => [$stray], 'action' => 'move'])->location();
        $admin->post($confirm, ['destination' => 'existing', 'target_url' => "/threads/{$kept}"])->assertRedirect();
        $mira->get($this->threadPath($kept))->assertDontSee('here from');
        $mira->get($this->threadPath($split))->assertDontSee('moved 1 post');
        $admin->get($this->threadPath($kept))->assertSee('moved 1 post here from <a href="/threads/' . $split . '/sunday-hike">“Sunday hike”</a>', false);
        $admin->get($this->threadPath($split))->assertSee('moved 1 post to <a href="/threads/' . $kept . '/printer-jams">“Printer jams”</a>', false);
    }

    public function testThreadsReadersMayNotSeeAreNotNamed(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Moderation notes', 'Internal', self::SUGGESTIONS);
        $admin = $this->adminClient();
        // Feedback & Ideas becomes a staff forum.
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, self::SUGGESTIONS, ['forum.view' => PermissionValue::Deny]);
        $permissions->saveEntries(SystemGroup::Guest->value, self::SUGGESTIONS, ['forum.view' => PermissionValue::Deny]);
        $permissions->rebuildAll();
        $admin->post("/threads/{$thread}/moderate", ['action' => 'move', 'node_id' => (string) self::GENERAL])->assertRedirect();

        $this->newClient()->get($this->threadPath($thread))->assertOk()
            ->assertSee('moved this thread to <a href="/forums/5/general-discussion">General Discussion</a>', false)
            ->assertDontSee('Feedback');
        $admin->get($this->threadPath($thread))->assertSee('moved this thread from <a href="/forums/10/feedback-ideas">Feedback &amp; Ideas</a> to', false);
    }

    public function testEventsKeepToThePageWhereTheyHappened(): void
    {
        $this->app()->container->get(Settings::class)->save(['posts_per_page' => 5]);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $admin = $this->adminClient();
        $thread = $this->startThread($mira, 'A long walk', 'Post 1');
        foreach (range(2, 11) as $n) {
            $this->reply($n % 2 === 0 ? $jonas : $mira, $thread, "Post {$n}");
            if ($n === 6) {
                $admin->post("/threads/{$thread}/moderate", ['action' => 'stick'])->assertRedirect();
            }
        }
        $admin->post("/threads/{$thread}/moderate", ['action' => 'lock'])->assertRedirect();

        $path = $this->threadPath($thread);
        $mira->get($path)->assertSee('Post 5')->assertDontSee('pinned this thread')->assertDontSee('locked this thread');
        $second = $mira->get($path . '?page=2')->assertSee('Post 10')->assertSee('pinned this thread')->assertDontSee('locked this thread')->body();
        $list = (int) strpos($second, 'data-post-list');
        $pinned = (int) strpos($second, 'pinned this thread', $list);
        self::assertTrue(strpos($second, '>Post 6<', $list) < $pinned && $pinned < strpos($second, '>Post 7<', $list), 'The pin stands between the posts it came between.');
        $third = $mira->get($path . '?page=3')->assertSee('Post 11')->assertSee('locked this thread')->assertDontSee('pinned this thread')->body();
        self::assertLessThan(strpos($third, 'locked this thread'), strpos($third, '>Post 11<'), 'The latest event follows the last post.');
    }

    public function testPlannedChangesAreMarkedAndEventsEndWithTheirThread(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Registration closes tonight');
        $admin = $this->adminClient();
        $admin->post("/threads/{$thread}/schedule", ['action' => 'lock', 'run_at' => gmdate('Y-m-d\TH:i', $this->clock->timestamp() + 3600)])->assertRedirect();
        $this->clock->advance(Duration::fromHours(1));
        $this->app()->container->get(BackgroundTasks::class)->run('thread_schedules');
        self::assertSame(1, (int) $this->scalar('SELECT scheduled FROM thread_events WHERE thread_id = ?', [$thread]));
        $this->newClient()->get($this->threadPath($thread))->assertSee('Admin</a> locked this thread', false)->assertSee('<span class="pill">Scheduled</span>', false);

        $admin->post("/threads/{$thread}/moderate", ['action' => 'delete', 'hard' => '1', 'reason' => 'Done'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_events'));
    }

    private function threadPath(int $id): string
    {
        return "/threads/{$id}/" . Str::slug((string) $this->thread($id)['title']);
    }
}
