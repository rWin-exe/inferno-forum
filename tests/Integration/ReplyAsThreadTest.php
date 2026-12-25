<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Settings\Settings;
use Inferno\Support\Str;

final class ReplyAsThreadTest extends ForumTestCase
{
    private const int OFF_TOPIC = 7;

    public function testAMemberAnswersAPostWithANewThread(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $original = $this->startThread($mira, 'Trail maintenance', 'Who repairs the bridge?');
        $post = $this->reply($jonas, $original, 'We should talk about funding first.');

        $mira->get($this->threadPath($original))->assertOk()
            ->assertSee('href="/posts/' . $post . '/new-thread"', false)
            ->assertSee('data-reply-as-thread', false);
        $this->newClient()->get($this->threadPath($original))->assertOk()->assertDontSee('data-reply-as-thread', false);
        $this->newClient()->get("/posts/{$post}/new-thread")->assertRedirect('/login');

        // Members who may start threads in the forum go straight to the form, which quotes the post.
        $mira->get("/posts/{$post}/new-thread")->assertRedirect('/forums/' . self::GENERAL . '/post-thread?reply_to=' . $post);
        $mira->get('/forums/' . self::GENERAL . "/post-thread?reply_to={$post}")->assertOk()
            ->assertSee('data-reply-origin', false)
            ->assertSee('Your thread will answer <a href="/posts/' . $post . '">a post by Jonas</a> in “Trail maintenance”', false)
            ->assertSee('<input type="hidden" name="reply_to" value="' . $post . '">', false)
            ->assertSee('post=' . $post . ']', false)
            ->assertSee('We should talk about funding first.')
            ->assertSee('data-draft-key="reply:' . $post . '"', false);
        // The forum is named once in the breadcrumbs.
        self::assertSame(1, substr_count($mira->get('/forums/' . self::GENERAL . '/post-thread')->body(), '<li><a href="/forums/' . self::GENERAL . '/general-discussion">General Discussion</a></li>'));

        // What the member writes is kept apart from their draft for a plain new thread.
        $mira->post('/api/drafts', ['key' => "reply:{$post}", 'message' => 'Half a plan for the bridge', 'title' => 'Funding'])->assertOk();
        $mira->get('/forums/' . self::GENERAL . "/post-thread?reply_to={$post}")->assertSee('Half a plan for the bridge')->assertDontSee('We should talk about funding first.');
        $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertDontSee('Half a plan for the bridge')->assertDontSee('data-reply-origin', false);

        $this->pass();
        $mira->post('/forums/' . self::GENERAL . '/post-thread', [
            'title' => 'Funding the bridge repair',
            'message' => "[quote=\"Jonas\" post={$post}]\nWe should talk about funding first.\n[/quote]\n\nHere is a plan.",
            'reply_to' => (string) $post,
        ])->assertRedirect('/threads/');
        $branch = (int) $this->scalar('SELECT MAX(id) FROM threads');
        self::assertSame($post, (int) $this->thread($branch)['reply_to_post_id']);
        self::assertSame(0, (int) $this->thread($original)['reply_to_post_id']);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM drafts WHERE draft_key = ?", ["reply:{$post}"]));
        // Jonas hears of it through the quote.
        self::assertSame(['quote'], static::$db->column('SELECT alert_type FROM alerts WHERE user_id = ?', [$this->memberId('Jonas')]));

        // Both threads tell of each other, naming the member even where moderators stay anonymous.
        $this->app()->container->get(Settings::class)->save(['thread_event_names' => false]);
        $guest = $this->newClient();
        $guest->get($this->threadPath($original))->assertOk()
            ->assertSee('Mira</a> replied to <a href="/posts/' . $post . '">a post by Jonas</a> in a new thread: <a href="' . $this->threadPath($branch) . '">“Funding the bridge repair”</a>', false);
        $page = $guest->get($this->threadPath($branch))->assertOk()
            ->assertSee('Mira</a> started this thread in reply to <a href="/posts/' . $post . '">a post by Jonas</a> in <a href="' . $this->threadPath($original) . '">“Trail maintenance”</a>', false)
            ->body();
        $list = (int) strpos($page, 'data-post-list');
        self::assertLessThan(strpos($page, 'Here is a plan.', $list), strpos($page, 'started this thread in reply to', $list), 'The origin stands before the first post.');
        $guest->get($this->threadPath($branch), ['Accept-Language' => 'de'])
            ->assertSee('hat dieses Thema als Antwort auf <a href="/posts/' . $post . '">einen Beitrag von Jonas</a> in', false);
    }

    public function testTheLinksFollowWhatEachReaderMaySee(): void
    {
        $this->countersMayDrift = true; // deletes a post by hand
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $kenji = $this->memberClient('Kenji');
        $original = $this->startThread($mira, 'Camera settings', 'Which aperture for portraits?');
        $post = $this->reply($jonas, $original, 'Wide open, f/1.8 if you have it.');

        // Guests may not read Off-Topic, so they do not learn of a thread there.
        static::$db->upsert('permission_entries', ['group_id' => 1, 'node_id' => self::OFF_TOPIC, 'permission' => 'forum.view', 'value' => 3], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $mira->get("/posts/{$post}/new-thread?forum=" . self::OFF_TOPIC)->assertRedirect('/forums/' . self::OFF_TOPIC . '/post-thread?reply_to=' . $post);
        $this->pass();
        $mira->post('/forums/' . self::OFF_TOPIC . '/post-thread', ['title' => 'Lenses I regret buying', 'message' => 'A tangent from the camera thread.', 'reply_to' => (string) $post])->assertRedirect('/threads/');
        $branch = (int) $this->scalar('SELECT MAX(id) FROM threads');

        $this->newClient()->get($this->threadPath($original))->assertOk()->assertDontSee('in a new thread:');
        $jonas->get($this->threadPath($original))->assertSee('Mira</a> replied to <a href="/posts/' . $post . '">a post by Jonas</a> in a new thread', false);
        // Readers who ignore Mira do not hear of her thread here.
        $kenji->post('/members/' . $this->memberId('Mira') . '/ignore')->assertRedirect();
        $kenji->get($this->threadPath($original))->assertOk()->assertDontSee('in a new thread:');

        // Once the post is gone, members see the new thread on its own; moderators still see where it came from.
        static::$db->update('posts', ['state' => 'deleted'], ['id' => $post]);
        $jonas->get($this->threadPath($branch))->assertOk()->assertDontSee('started this thread in reply to');
        $this->adminClient()->get($this->threadPath($branch))->assertSee('started this thread in reply to');
        $jonas->get($this->threadPath($original))->assertSee('Mira</a> replied in a new thread: <a href="' . $this->threadPath($branch) . '">', false);

        // An erased account is named as such.
        static::$db->update('thread_events', ['user_id' => 0], ['thread_id' => $original]);
        $jonas->get($this->threadPath($original))->assertSee('Deleted member</span> replied in a new thread', false);
    }

    public function testThreadsMembersCannotReplyToStayQuiet(): void
    {
        $mira = $this->memberClient('Mira');
        $kenji = $this->memberClient('Kenji');
        $locked = $this->startThread($mira, 'Club rules', 'Please read before posting.');
        $lockedPost = (int) $this->thread($locked)['first_post_id'];
        $this->adminClient()->post("/threads/{$locked}/moderate", ['action' => 'lock'])->assertRedirect();
        $banned = $this->startThread($mira, 'Heated debate', 'Tabs or spaces?');
        $bannedPost = (int) $this->thread($banned)['first_post_id'];
        static::$db->execute(
            'INSERT INTO thread_reply_bans (thread_id, user_id, banned_by_user_id, reason, expires_at, created_at) VALUES (?, ?, 1, ?, 0, ?)',
            [$banned, $this->memberId('Kenji'), '', $this->clock->timestamp()],
        );

        // A locked thread can still be answered elsewhere, but it gains no line; neither does a thread Kenji is kept out of.
        foreach ([[$locked, $lockedPost, 'Rules, discussed'], [$banned, $bannedPost, 'Spaces, obviously']] as [$thread, $post, $title]) {
            $kenji->get($this->threadPath($thread))->assertSee('href="/posts/' . $post . '/new-thread"', false);
            $this->pass();
            $kenji->post('/forums/' . self::GENERAL . '/post-thread', ['title' => $title, 'message' => 'Picking this up here.', 'reply_to' => (string) $post])->assertRedirect('/threads/');
            $branch = (int) $this->scalar('SELECT MAX(id) FROM threads');
            self::assertSame($post, (int) $this->thread($branch)['reply_to_post_id']);
            self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM thread_events WHERE thread_id = ? AND event = 'branch'", [$thread]));
            $kenji->get($this->threadPath($branch))->assertSee('Kenji</a> started this thread in reply to', false);
        }
    }

    public function testMembersChooseAForumWhereTheyMayNotStartThreads(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $news = $this->startThread($admin, 'New posting rules', 'They apply from Monday.', self::ANNOUNCEMENTS);
        $post = (int) $this->thread($news)['first_post_id'];

        $mira->get($this->threadPath($news))->assertSee('href="/posts/' . $post . '/new-thread"', false);
        // The list holds the forums that take her threads, under their categories.
        $chooser = $mira->get("/posts/{$post}/new-thread")->assertOk()
            ->assertSee('data-choose-forum', false)
            ->assertDontSee('<option value="' . self::ANNOUNCEMENTS . '"', false)
            ->body();
        self::assertMatchesRegularExpression('/<option value="' . self::GENERAL . '"\s+selected>— General Discussion</', $chooser);
        self::assertMatchesRegularExpression('/<option value="\d+" disabled\s*>Community<\/option>/', $chooser);
        // A forum that does not take the member's threads leads back to the choice.
        $mira->get("/posts/{$post}/new-thread?forum=" . self::ANNOUNCEMENTS)->assertOk()->assertSee('data-choose-forum', false);
        $mira->get("/posts/{$post}/new-thread?forum=" . self::GENERAL)->assertRedirect('/forums/' . self::GENERAL . '/post-thread?reply_to=' . $post);
        $mira->get('/forums/' . self::GENERAL . "/post-thread?reply_to={$post}")->assertOk()
            ->assertSee('href="/posts/' . $post . '/new-thread?choose=1"', false);
        // The choice is open from the form too, even where the post's own forum would take the thread.
        $own = $this->reply($mira, $this->startThread($mira, 'Weekend plans', 'Anyone around?'), 'I am.');
        $mira->get("/posts/{$own}/new-thread?choose=1")->assertOk()->assertSee('data-choose-forum', false);
    }

    public function testPostsTheMemberCannotSeeCannotBeAnswered(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $hidden = $this->startThread($admin, 'Staff planning', 'Internal notes.', self::OFF_TOPIC);
        $post = (int) $this->thread($hidden)['first_post_id'];
        static::$db->upsert('permission_entries', ['group_id' => 2, 'node_id' => self::OFF_TOPIC, 'permission' => 'forum.view', 'value' => 3], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(PermissionService::class)->rebuildAll();

        $mira->get("/posts/{$post}/new-thread")->assertStatus(404);
        $mira->get('/forums/' . self::GENERAL . "/post-thread?reply_to={$post}")->assertStatus(404);
        // A thread sent anyway stands on its own.
        $mira->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Guessing games', 'message' => 'Nothing to see here.', 'reply_to' => (string) $post])->assertRedirect('/threads/');
        $branch = (int) $this->scalar('SELECT MAX(id) FROM threads');
        self::assertSame(0, (int) $this->thread($branch)['reply_to_post_id']);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM thread_events WHERE event = 'branch'"));
        // Drafts for such threads are kept under their own key.
        $mira->post('/api/drafts', ['key' => 'reply:abc', 'message' => 'x'])->assertStatus(422);
    }

    private function memberId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    private function threadPath(int $id): string
    {
        return "/threads/{$id}/" . Str::slug((string) $this->thread($id)['title']);
    }
}
