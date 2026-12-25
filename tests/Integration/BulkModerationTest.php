<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Admin\Maintenance;
use Inferno\Settings\Settings;

/**
 * Inline moderation of several threads or posts, merging threads and moving
 * posts. After each change, the stored counters, positions and search index
 * must equal what a full rebuild computes from scratch.
 */
final class BulkModerationTest extends ForumTestCase
{
    private const int SHOWCASE = 6;
    private const int OFF_TOPIC = 7;

    public function testModeratorsChangeSeveralThreadsAtOnce(): void
    {
        $mira = $this->memberClient('Mira');
        [$a, $b, $c] = [$this->startThread($mira, 'Alpha thread'), $this->startThread($mira, 'Beta thread'), $this->startThread($mira, 'Gamma thread')];
        $admin = $this->adminClient();

        $back = '/forums/' . self::GENERAL . '/general-discussion';
        $admin->get($back)->assertOk()->assertSee('form="bulk-threads"')->assertSee('id="bulk-threads"');
        $mira->get($back)->assertOk()->assertDontSee('bulk-threads');
        $admin->post('/mod/threads', ['ids' => [$a, $b], 'action' => 'lock', 'return' => $back])->assertRedirect($back);
        self::assertSame([1, 1, 0], [(int) $this->thread($a)['is_locked'], (int) $this->thread($b)['is_locked'], (int) $this->thread($c)['is_locked']]);
        $admin->get($back)->assertSee('2 threads changed.');

        // Threads already in that state are skipped and counted.
        $admin->post('/mod/threads', ['ids' => [$a, $c], 'action' => 'lock', 'return' => $back]);
        $admin->get($back)->assertSee('1 thread changed; 1 skipped');
        $admin->post('/mod/threads', ['ids' => [$a, $b, $c], 'action' => 'stick', 'return' => $back]);
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM threads WHERE is_sticky = 1'));
        self::assertSame(6, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action IN ('thread_lock', 'thread_stick')"));

        // Members without moderation rights are refused outright; a foreign return address is ignored.
        $mira->post('/mod/threads', ['ids' => [$a], 'action' => 'unlock'])->assertStatus(403);
        $admin->post('/mod/threads', ['ids' => [$a], 'action' => 'unlock', 'return' => '//evil.example/'])->assertRedirect('/');
        $admin->post('/mod/threads', ['ids' => [], 'action' => 'lock', 'return' => $back])->assertRedirect($back);
    }

    public function testDeletingAndMovingThreadsGoThroughAConfirmationPage(): void
    {
        $mira = $this->memberClient('Mira');
        [$a, $b] = [$this->startThread($mira, 'Alpha thread'), $this->startThread($mira, 'Beta thread')];
        $admin = $this->adminClient();
        $back = '/forums/' . self::GENERAL . '/general-discussion';

        $confirm = $admin->post('/mod/threads', ['ids' => [$a, $b], 'action' => 'delete', 'return' => $back])->assertRedirect('/mod/threads/delete?');
        $page = $admin->get($confirm->location())->assertOk()->assertSee('Delete threads')->assertSee('Alpha thread')->assertSee('Beta thread');
        $page->assertSee('2 threads are selected.')->assertSee('name="hard"');
        $admin->post($confirm->location(), ['reason' => 'Off topic'])->assertRedirect($back);
        self::assertSame(['deleted', 'deleted'], [$this->thread($a)['state'], $this->thread($b)['state']]);
        self::assertSame('Off topic', $this->scalar("SELECT reason FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$a]));

        $admin->post('/mod/threads', ['ids' => [$a, $b], 'action' => 'restore', 'return' => $back]);
        $move = $admin->post('/mod/threads', ['ids' => [$a, $b], 'action' => 'move', 'return' => $back])->assertRedirect('/mod/threads/move?');
        $admin->get($move->location())->assertOk()->assertSee('Showcase');
        $admin->post($move->location(), ['node_id' => (string) self::SHOWCASE])->assertRedirect($back);
        self::assertSame([self::SHOWCASE, self::SHOWCASE], [(int) $this->thread($a)['node_id'], (int) $this->thread($b)['node_id']]);
        self::assertSame(2, (int) $this->node(self::SHOWCASE)['thread_count']);
        self::assertSame(0, (int) $this->node(self::GENERAL)['thread_count']);
        $this->assertDerivedDataIsConsistent();
    }

    public function testMergingThreadsBringsEverythingAlong(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $ken = $this->memberClient('Ken');
        $older = $this->startThread($mira, 'Printer jams', 'My printer jams every time.');
        $this->reply($jonas, $older, 'Have you cleaned the rollers?');
        $newer = $this->startThread($jonas, 'Printer jam again', 'Same problem with my printer.');
        $this->reply($ken, $newer, 'Mine too, since the update.');
        $ken->post("/threads/{$newer}/watch")->assertRedirect();
        $ken->post("/threads/{$older}/watch")->assertRedirect(); // watching both must not collide
        $jonas->post("/threads/{$newer}/poll/create", ['poll_question' => 'Which model?', 'poll_options' => ['Laser', 'Inkjet']])->assertRedirect("/threads/{$newer}/");
        static::$db->update('threads', ['view_count' => 40], ['id' => $older]);
        static::$db->update('threads', ['view_count' => 2], ['id' => $newer]);
        $threadsOfJonas = (int) $this->scalar("SELECT thread_count FROM users WHERE username = 'Jonas'");
        $admin = $this->adminClient();

        $confirm = $admin->post('/mod/threads', ['ids' => [$newer, $older], 'action' => 'merge'])->assertRedirect('/mod/threads/merge?');
        $page = $admin->get($confirm->location())->assertOk();
        self::assertMatchesRegularExpression('~value="' . $older . '"\s+checked~', $page->body(), 'The oldest thread is the default target.');
        $admin->post($confirm->location(), ['target' => (string) $older])->assertRedirect("/threads/{$older}/");

        self::assertNull($this->row('SELECT id FROM threads WHERE id = ?', [$newer]));
        $merged = $this->thread($older);
        self::assertSame(3, (int) $merged['reply_count']);
        self::assertSame(42, (int) $merged['view_count']);
        self::assertSame(1, (int) $merged['has_poll']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM polls WHERE thread_id = ?', [$older]));
        self::assertSame(
            ['My printer jams every time.', 'Have you cleaned the rollers?', 'Same problem with my printer.', 'Mine too, since the update.'],
            static::$db->column('SELECT message FROM posts WHERE thread_id = ? ORDER BY position', [$older]),
        );
        self::assertSame([0, 1, 2, 3], array_map(intval(...), static::$db->column('SELECT position FROM posts WHERE thread_id = ? ORDER BY position', [$older])));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM thread_watches WHERE thread_id = ? AND user_id = ?', [$older, $this->userId('Ken')]));
        self::assertSame($threadsOfJonas - 1, (int) $this->scalar("SELECT thread_count FROM users WHERE username = 'Jonas'"));
        self::assertSame(['thread_merge'], static::$db->column("SELECT action FROM moderation_log WHERE action = 'thread_merge'"));

        // The merged thread's address leads on, for everyone who can see the result.
        $this->newClient()->get("/threads/{$newer}/printer-jam-again")->assertStatus(301)->assertRedirect("/threads/{$older}/printer-jams");
        $this->newClient()->get("/threads/{$newer}/unread")->assertStatus(301)->assertRedirect("/threads/{$older}/unread");
        $this->assertDerivedDataIsConsistent();
    }

    public function testMergedThreadsKeepHiddenMessagesHidden(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $kept = $this->startThread($mira, 'Original question', 'The real question.');
        $duplicate = $this->startThread($jonas, 'Duplicate question', 'Asked twice by mistake.');
        $admin = $this->adminClient();
        $admin->post("/threads/{$duplicate}/moderate", ['action' => 'delete', 'reason' => 'Duplicate'])->assertRedirect();
        $messagesOfJonas = (int) $this->scalar("SELECT message_count FROM users WHERE username = 'Jonas'");

        // A hidden thread cannot be the target…
        $confirm = $admin->post('/mod/threads', ['ids' => [$kept, $duplicate], 'action' => 'merge'])->location();
        $admin->post($confirm, ['target' => (string) $duplicate], ['Referer' => 'http://localhost' . $confirm])->assertRedirect($confirm);
        self::assertNotNull($this->row('SELECT id FROM threads WHERE id = ?', [$duplicate]));

        // …but it can be merged, and its messages stay deleted, with the reason.
        $admin->post($confirm, ['target' => (string) $kept])->assertRedirect("/threads/{$kept}/");
        $post = $this->row("SELECT id, state FROM posts WHERE message = 'Asked twice by mistake.'") ?? [];
        self::assertSame('deleted', $post['state']);
        self::assertSame('Duplicate', $this->scalar("SELECT reason FROM deletion_log WHERE content_type = 'post' AND content_id = ?", [$post['id']]));
        self::assertSame(0, (int) $this->thread($kept)['reply_count']);
        self::assertSame($messagesOfJonas, (int) $this->scalar("SELECT message_count FROM users WHERE username = 'Jonas'"));
        $this->newClient()->get("/threads/{$kept}/original-question")->assertOk()->assertDontSee('Asked twice by mistake.');
        $this->assertDerivedDataIsConsistent();
    }

    public function testSplittingPostsIntoANewThread(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $ken = $this->memberClient('Ken');
        $thread = $this->startThread($mira, 'Best hiking boots', 'Which boots do you wear?');
        $offTopic = $this->reply($jonas, $thread, 'Unrelated: anyone up for a hike on Sunday?');
        $this->reply($ken, $thread, 'Leather ones, always.');
        $answer = $this->reply($mira, $thread, 'Count me in for Sunday!');
        $threadsOfJonas = (int) $this->scalar("SELECT thread_count FROM users WHERE username = 'Jonas'");
        // Messages in Off-Topic do not count towards members' statistics.
        static::$db->update('nodes', ['count_messages' => false], ['id' => self::OFF_TOPIC]);
        $messages = static fn (): array => array_map(intval(...), static::$db->column("SELECT message_count FROM users WHERE username IN ('Mira', 'Jonas', 'Ken') ORDER BY username"));
        [$jonasBefore, $kenBefore, $miraBefore] = $messages();
        $admin = $this->adminClient();

        $admin->get("/threads/{$thread}/best-hiking-boots")->assertOk()->assertSee('form="bulk-posts"')->assertSee('id="bulk-posts"');
        $mira->get("/threads/{$thread}/best-hiking-boots")->assertOk()->assertDontSee('bulk-posts');
        $confirm = $admin->post('/mod/posts', ['thread' => (string) $thread, 'ids' => [$offTopic, $answer], 'action' => 'move'])->assertRedirect('/mod/posts/move?');
        $admin->get($confirm->location())->assertOk()->assertSee('Unrelated: anyone up for a hike')->assertSee('Count me in for Sunday!');
        $response = $admin->post($confirm->location(), ['destination' => 'new', 'title' => 'Sunday hike', 'node_id' => (string) self::OFF_TOPIC]);
        preg_match('~/threads/(\d+)/sunday-hike~', $response->assertRedirect('/threads/')->location(), $m);
        $new = $this->thread((int) ($m[1] ?? 0));

        self::assertSame([self::OFF_TOPIC, 'Jonas', $offTopic, 1], [(int) $new['node_id'], $new['username'], (int) $new['first_post_id'], (int) $new['reply_count']]);
        self::assertSame((int) $this->scalar('SELECT created_at FROM posts WHERE id = ?', [$offTopic]), (int) $new['created_at']);
        self::assertSame(1, (int) $this->thread($thread)['reply_count']);
        self::assertSame($threadsOfJonas + 1, (int) $this->scalar("SELECT thread_count FROM users WHERE username = 'Jonas'"));
        self::assertSame([$jonasBefore - 1, $kenBefore, $miraBefore - 1], $messages());
        self::assertSame(1, (int) $this->node(self::OFF_TOPIC)['thread_count']);
        self::assertSame(['thread_split'], static::$db->column("SELECT action FROM moderation_log WHERE action = 'thread_split'"));
        $this->assertDerivedDataIsConsistent();
    }

    public function testMovingPostsIntoAnExistingThread(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $source = $this->startThread($mira, 'Camera advice', 'Which camera for beginners?');
        $second = $this->reply($jonas, $source, 'A used mirrorless one.');
        $this->reply($mira, $source, 'Thanks, that helps.');
        $target = $this->startThread($jonas, 'Photography corner', 'Share your pictures here.');
        $admin = $this->adminClient();
        $first = (int) $this->thread($source)['first_post_id'];

        // The first post may move: the thread then starts with its oldest remaining post.
        $confirm = $admin->post('/mod/posts', ['thread' => (string) $source, 'ids' => [$first], 'action' => 'move'])->location();
        $admin->post($confirm, ['destination' => 'existing', 'target_url' => "http://localhost/threads/{$target}/photography-corner?page=1"])
            ->assertRedirect("/posts/{$first}");
        $remaining = $this->thread($source);
        self::assertSame([$second, 'Jonas', 1], [(int) $remaining['first_post_id'], $remaining['username'], (int) $remaining['reply_count']]);
        self::assertSame($first, (int) $this->thread($target)['first_post_id'], 'The older post now starts the target thread.');
        self::assertSame('Mira', $this->thread($target)['username']);

        // Addresses that do not lead to a visible thread on this board are refused.
        foreach (["https://elsewhere.example/threads/{$target}", '/threads/999999', 'not a link', (string) $source] as $address) {
            $admin->post($confirm, ['destination' => 'existing', 'target_url' => $address], ['Referer' => 'http://localhost' . $confirm])->assertRedirect($confirm);
        }

        // Moving every remaining post empties the thread, which then redirects.
        $confirm = $admin->post('/mod/posts', ['thread' => (string) $source, 'ids' => static::$db->column('SELECT id FROM posts WHERE thread_id = ?', [$source]), 'action' => 'move'])->location();
        $admin->post($confirm, ['destination' => 'existing', 'target_url' => "/posts/{$first}"])->assertRedirect('/posts/');
        self::assertNull($this->row('SELECT id FROM threads WHERE id = ?', [$source]));
        self::assertSame($target, (int) $this->scalar('SELECT target_thread_id FROM thread_redirects WHERE thread_id = ?', [$source]));
        self::assertSame(3, (int) $this->thread($target)['reply_count']);
        $this->assertDerivedDataIsConsistent();
    }

    public function testSolutionsFollowTheirPostAndHiddenPostsAreNeverStranded(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $question = $this->startThread($mira, 'Router keeps restarting', 'Any idea why?');
        $admin = $this->adminClient();
        $admin->post("/threads/{$question}/type", ['type' => 'question'])->assertRedirect();
        $answer = $this->reply($jonas, $question, 'Update the firmware.');
        $mira->post("/posts/{$answer}/solution", ['mark' => '1'])->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT solution_count FROM users WHERE username = 'Jonas'"));

        $confirm = $admin->post('/mod/posts', ['thread' => (string) $question, 'ids' => [$answer], 'action' => 'move'])->location();
        $admin->post($confirm, ['destination' => 'new', 'title' => 'Firmware updates', 'node_id' => (string) self::GENERAL])->assertRedirect('/threads/');
        self::assertSame(0, (int) $this->thread($question)['solution_post_id']);
        self::assertSame(0, (int) $this->scalar("SELECT solution_count FROM users WHERE username = 'Jonas'"));

        // A thread may not be left with only messages that await approval.
        $this->app()->container->get(Settings::class)->save(['filtered_words' => 'casino']);
        $held = $this->reply($jonas, $question, 'Try the casino trick.');
        self::assertSame('moderated', $this->scalar('SELECT state FROM posts WHERE id = ?', [$held]));
        $first = (int) $this->thread($question)['first_post_id'];
        $confirm = $admin->post('/mod/posts', ['thread' => (string) $question, 'ids' => [$first], 'action' => 'move'])->location();
        $admin->post($confirm, ['destination' => 'new', 'title' => 'Moved start', 'node_id' => (string) self::GENERAL], ['Referer' => 'http://localhost' . $confirm])
            ->assertRedirect($confirm);
        $admin->get($confirm)->assertSee('would be left with hidden messages only');
        self::assertSame($question, (int) $this->scalar('SELECT thread_id FROM posts WHERE id = ?', [$first]));
        $this->assertDerivedDataIsConsistent();
    }

    public function testModeratorsApproveRestoreAndDeleteSeveralPosts(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Weekend plans');
        $this->app()->container->get(Settings::class)->save(['filtered_words' => 'casino']);
        $heldA = $this->reply($jonas, $thread, 'Casino night?');
        $heldB = $this->reply($jonas, $thread, 'Or the casino boat?');
        $plain = $this->reply($jonas, $thread, 'Or just a walk.');
        $admin = $this->adminClient();
        $first = (int) $this->thread($thread)['first_post_id'];
        $back = "/threads/{$thread}/weekend-plans";

        $admin->post('/mod/posts', ['thread' => (string) $thread, 'ids' => [$heldA, $heldB, $plain], 'action' => 'approve', 'return' => $back])->assertRedirect($back);
        self::assertSame(['visible', 'visible'], static::$db->column('SELECT state FROM posts WHERE id IN (?) ORDER BY id', [[$heldA, $heldB]]));
        $admin->get($back)->assertSee('2 messages changed; 1 skipped');

        // The first post is left alone: it stands for the thread.
        $confirm = $admin->post('/mod/posts', ['thread' => (string) $thread, 'ids' => [$first, $heldA, $plain], 'action' => 'delete', 'return' => $back])->location();
        $admin->get($confirm)->assertOk()->assertSee('not deleted here');
        $admin->post($confirm, ['reason' => 'Spam'])->assertRedirect($back);
        self::assertSame(['visible', 'deleted', 'visible', 'deleted'], static::$db->column('SELECT state FROM posts WHERE thread_id = ? ORDER BY id', [$thread]));
        self::assertSame('visible', $this->thread($thread)['state']);

        $admin->post('/mod/posts', ['thread' => (string) $thread, 'ids' => [$heldA, $plain], 'action' => 'restore', 'return' => $back]);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM posts WHERE thread_id = ? AND state <> 'visible'", [$thread]));

        $mira->post('/mod/posts', ['thread' => (string) $thread, 'ids' => [$heldA], 'action' => 'approve'])->assertStatus(403);
        $mira->get("/mod/posts/delete?thread={$thread}&ids={$heldA}")->assertStatus(403);
        $this->assertDerivedDataIsConsistent();
    }

    /**
     * Counters, positions and the search index equal what the rebuild tools compute.
     */
    private function assertDerivedDataIsConsistent(): void
    {
        $snapshot = static fn (): array => [
            'threads' => static::$db->select('SELECT id, reply_count, first_post_id, last_post_id, last_post_at, last_post_user_id FROM threads ORDER BY id'),
            'posts' => static::$db->select('SELECT id, thread_id, position FROM posts ORDER BY id'),
            'nodes' => static::$db->select('SELECT id, thread_count, post_count, last_post_id, last_thread_id FROM nodes ORDER BY id'),
            'users' => static::$db->select('SELECT id, message_count, thread_count, solution_count FROM users ORDER BY id'),
            'search' => static::$db->select("SELECT content_id, thread_id, node_id, title FROM search_index WHERE content_type = 'post' ORDER BY content_id"),
            'tags' => static::$db->select('SELECT id, use_count FROM tags ORDER BY id'),
        ];
        $stored = $snapshot();
        $maintenance = $this->app()->container->get(Maintenance::class);
        $maintenance->rebuildThreads();
        $maintenance->rebuildForums();
        $maintenance->rebuildMembers();
        $maintenance->rebuildSearch();
        self::assertEquals($snapshot(), $stored);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
