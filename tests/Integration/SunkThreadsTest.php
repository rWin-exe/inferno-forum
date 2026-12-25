<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\System\BackgroundTasks;
use Inferno\Tests\Support\TestClient;
use Time\Duration;

/**
 * Sinking a thread: lists place it by when it was started, so it goes down at
 * once and new replies no longer bring it back to the top.
 */
final class SunkThreadsTest extends ForumTestCase
{
    private const int SHOWCASE = 6;
    private const string FORUM = '/forums/' . self::GENERAL . '/general-discussion';

    public function testASunkThreadGoesDownAtOnceAndStaysThereWhenAnswered(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        [, $heated, $photos] = $this->threeThreads($mira);
        $this->reply($jonas, $heated, 'You are all wrong.');
        self::assertSame(['Heated argument', 'Holiday photos', 'Garden plans'], $this->titles($jonas, self::FORUM));

        $admin = $this->adminClient();
        $admin->follow($admin->get("/threads/{$heated}"))->assertSee('Sink thread')->assertDontSee('Let thread rise again');
        $admin->post("/threads/{$heated}/moderate", ['action' => 'sink'])->assertRedirect("/threads/{$heated}/heated-argument");

        // It now lies where it was started, between the other two, and an answer leaves it there.
        $sunk = ['Holiday photos', 'Heated argument', 'Garden plans'];
        self::assertSame($sunk, $this->titles($jonas, self::FORUM));
        $this->reply($jonas, $heated, 'And another thing!');
        self::assertSame($sunk, $this->titles($jonas, self::FORUM));
        self::assertSame($sunk, $this->titles($jonas, '/whats-new'));
        self::assertSame(['Garden plans', 'Heated argument', 'Holiday photos'], $this->titles($jonas, self::FORUM . '?dir=asc'));
        // Other orders do not change, and the last post is still told as it is.
        self::assertSame('Heated argument', $this->titles($jonas, self::FORUM . '?sort=replies')[0]);
        $row = $this->thread($heated);
        self::assertSame([1, $row['created_at'], 2], [(int) $row['is_sunk'], $row['bumped_at'], (int) $row['reply_count']]);
        self::assertGreaterThan((int) $row['bumped_at'], (int) $row['last_post_at']);

        // Nobody is kept in the dark about it.
        $jonas->get(self::FORUM)->assertSee('Sunk');
        $jonas->follow($jonas->get("/threads/{$heated}"))->assertSee('Sunk')->assertSee('This thread is sunk: new replies no longer bring it back to the top.')
            ->assertSee('sank this thread: new replies no longer bring it back to the top')->assertDontSee('name="action" value="unsink"');

        // Raised again, it goes where its last post belongs, and new replies count again.
        $admin->follow($admin->get("/threads/{$heated}"))->assertSee('Let thread rise again');
        $admin->post("/threads/{$heated}/moderate", ['action' => 'unsink'])->assertRedirect();
        self::assertSame(['Heated argument', 'Holiday photos', 'Garden plans'], $this->titles($jonas, self::FORUM));
        $this->reply($jonas, $photos, 'Lovely pictures.');
        $this->reply($jonas, $heated, 'Peace.');
        self::assertSame(['Heated argument', 'Holiday photos', 'Garden plans'], $this->titles($jonas, self::FORUM));
        $jonas->follow($jonas->get("/threads/{$heated}"))->assertSee('let this thread rise again with new replies')->assertDontSee('This thread is sunk');
        self::assertSame(['thread_sink', 'thread_unsink'], static::$db->column("SELECT action FROM moderation_log WHERE content_type = 'thread' AND content_id = ? ORDER BY id", [$heated]));
        $admin->get('/mod/log')->assertSee('Sank thread')->assertSee('Let thread rise again');
    }

    public function testItIsNotTheForumsLatestPostNorListedAmongTheLatestAndMostPopular(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        [, $heated] = $this->threeThreads($mira);
        $this->reply($jonas, $heated, 'You are all wrong, says the reply.');
        $this->reply($mira, $heated, 'No, you are.');
        $guest = $this->newClient();
        self::assertSame('Heated argument', $this->node(self::GENERAL)['last_thread_title']);
        self::assertContains('Heated argument', $this->titles($guest, '/whats-new?tab=popular'));

        $this->adminClient()->post("/threads/{$heated}/moderate", ['action' => 'sink'])->assertRedirect();
        self::assertSame('Holiday photos', $this->node(self::GENERAL)['last_thread_title']);
        $this->reply($jonas, $heated, 'And another thing, says the reply!');
        $forum = $this->node(self::GENERAL);
        self::assertSame(['Holiday photos', 6], [$forum['last_thread_title'], (int) $forum['post_count']], 'The reply counts, but the forum shows the thread its list shows first.');

        $this->newClient()->get('/')->assertOk()->assertDontSee('Heated argument');
        $this->newClient()->get('/whats-new?tab=posts')->assertOk()->assertDontSee('says the reply')->assertSee('Holiday photos');
        self::assertNotContains('Heated argument', $this->titles($this->newClient(), '/whats-new?tab=popular'));
        // One member's own posts are told in full.
        $profile = (int) $this->scalar("SELECT id FROM users WHERE username = 'Jonas'");
        $jonas->follow($jonas->get("/members/{$profile}?tab=activity"))->assertSee('And another thing, says the reply!');
    }

    public function testInAForumOfItsOwnItRemainsTheLatestPost(): void
    {
        $mira = $this->memberClient('Mira');
        $only = $this->startThread($mira, 'The only thread', node: self::SHOWCASE);
        $this->adminClient()->post("/threads/{$only}/moderate", ['action' => 'sink'])->assertRedirect();
        $reply = $this->reply($mira, $only, 'Still here.');
        $forum = $this->node(self::SHOWCASE);
        self::assertSame(['The only thread', $reply, 2], [$forum['last_thread_title'], (int) $forum['last_post_id'], (int) $forum['post_count']]);
    }

    public function testNewRepliesAreMarkedButDoNotCallMembersBack(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        [$garden, $heated, $photos] = $this->threeThreads($mira);
        $this->adminClient()->post("/threads/{$heated}/moderate", ['action' => 'sink'])->assertRedirect();

        // New to the member, it is found like any other thread.
        self::assertSame(['Holiday photos', 'Heated argument', 'Garden plans'], $this->titles($jonas, '/whats-new?tab=unread'));
        foreach ([$garden, $heated, $photos] as $thread) {
            $jonas->follow($jonas->get("/threads/{$thread}"));
        }
        self::assertSame([], $this->titles($jonas, '/whats-new?tab=unread'));
        self::assertSame(0, $this->unreadForums($jonas), 'With every thread read, so is the forum.');

        $this->pass();
        $this->reply($mira, $heated, 'Is anyone still listening?');
        self::assertSame([], $this->titles($jonas, '/whats-new?tab=unread'));
        self::assertSame(0, $this->unreadForums($jonas));
        // Who looks into the forum sees that there is something new, and gets to it.
        $jonas->get(self::FORUM)->assertSee("href=\"/threads/{$heated}/unread\"");
        // Reading another new thread clears the forum, whatever happens in the sunk one.
        $this->pass();
        $news = $this->startThread($mira, 'Fresh news');
        self::assertSame(1, $this->unreadForums($jonas));
        $jonas->follow($jonas->get("/threads/{$news}"));
        self::assertSame(0, $this->unreadForums($jonas));
    }

    public function testOnlyThoseWithTheRightSinkThreads(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'My own thread');
        $mira->follow($mira->get("/threads/{$thread}"))->assertDontSee('Sink thread');
        $mira->post("/threads/{$thread}/moderate", ['action' => 'sink'])->assertStatus(403);
        self::assertSame(0, (int) $this->thread($thread)['is_sunk']);

        // Moderators have it, as they have the right to pin threads.
        $this->createMember('Ken', 'Moderator-pass-1', 3);
        $ken = $this->newClient();
        $ken->login('Ken', 'Moderator-pass-1')->assertRedirect('/');
        $ken->post("/threads/{$thread}/moderate", ['action' => 'sink'])->assertRedirect();
        self::assertSame(1, (int) $this->thread($thread)['is_sunk']);
    }

    public function testSeveralThreadsAreSunkAtOnceOrAtASetTime(): void
    {
        $mira = $this->memberClient('Mira');
        [$garden, $heated, $photos] = $this->threeThreads($mira);
        $admin = $this->adminClient();
        $admin->get(self::FORUM)->assertSee('value="sink"')->assertSee('value="unsink"');
        $admin->post('/mod/threads', ['ids' => [$garden, $heated], 'action' => 'sink', 'return' => self::FORUM])->assertRedirect(self::FORUM);
        self::assertSame([1, 1, 0], $this->sunk($garden, $heated, $photos));
        $admin->post('/mod/threads', ['ids' => [$garden, $photos], 'action' => 'unsink', 'return' => self::FORUM])->assertRedirect(self::FORUM);
        self::assertSame([0, 1, 0], $this->sunk($garden, $heated, $photos));
        $admin->get(self::FORUM)->assertSee('1 thread changed; 1 skipped');

        $admin->post("/threads/{$photos}/schedule", ['action' => 'sink', 'run_at' => gmdate('Y-m-d\TH:i', $this->clock->timestamp() + 7200)])->assertRedirect();
        $admin->get("/threads/{$photos}/schedule")->assertSee('Sink thread');
        $this->clock->advance(Duration::fromSeconds(7200));
        $this->app()->container->get(BackgroundTasks::class)->run('thread_schedules');
        self::assertSame([0, 1, 1], $this->sunk($garden, $heated, $photos));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'thread_sink' AND details LIKE '%scheduled%'"));
    }

    public function testAMacroSinksBeforeItsReply(): void
    {
        $mira = $this->memberClient('Mira');
        [, $heated] = $this->threeThreads($mira);
        $admin = $this->adminClient();
        $admin->post('/admin/macros/create', ['title' => 'Cool down', 'reply' => 'Take a break, please.', 'sunk' => '1'])->assertRedirect('/admin/macros');
        $admin->get('/admin/macros')->assertSee('Cool down');
        $macro = (int) $this->scalar("SELECT id FROM mod_macros WHERE title = 'Cool down'");
        $admin->get("/admin/macros/{$macro}/edit")->assertOk()->assertSee('<option value="1" selected>Sink thread</option>');

        $admin->post("/threads/{$heated}/macros/{$macro}")->assertRedirect("/threads/{$heated}/");
        self::assertSame(1, (int) $this->thread($heated)['reply_count']);
        self::assertSame(['Holiday photos', 'Heated argument', 'Garden plans'], $this->titles($mira, self::FORUM));
        self::assertSame('Holiday photos', $this->node(self::GENERAL)['last_thread_title']);
    }

    public function testBatchChangesFindAndRaiseSunkThreads(): void
    {
        $mira = $this->memberClient('Mira');
        [$garden, $heated, $photos] = $this->threeThreads($mira);
        $admin = $this->adminClient();
        $admin->post('/admin/batch/threads', ['node_ids' => [(string) self::GENERAL], 'started_by' => 'Mira', 'action' => 'sink'])->assertRedirect();
        self::assertSame([1, 1, 1], $this->sunk($garden, $heated, $photos));
        $admin->post("/threads/{$photos}/moderate", ['action' => 'unsink'])->assertRedirect();
        $admin->get('/admin/batch/threads?preview=1&sunk=1')->assertOk()->assertSee('2 threads match.')->assertDontSee('Holiday photos');
        $admin->get('/admin/batch/threads?preview=1&sunk=0&node_ids%5B%5D=' . self::GENERAL)->assertSee('Holiday photos')->assertDontSee('Heated argument');
        $admin->post('/admin/batch/threads', ['sunk' => '1', 'action' => 'unsink'])->assertRedirect();
        self::assertSame([0, 0, 0], $this->sunk($garden, $heated, $photos));
    }

    public function testItsPlaceFollowsItsFirstPostWhenPostsMove(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        [$garden, $heated, $photos] = $this->threeThreads($mira);
        $this->reply($jonas, $heated, 'You are all wrong.');
        $admin = $this->adminClient();
        $admin->post("/threads/{$heated}/moderate", ['action' => 'sink'])->assertRedirect();

        // Merged with an older thread, it was started when that one was. (Every test ends with a full recount.)
        $merge = $admin->post('/mod/threads', ['ids' => [$garden, $heated], 'action' => 'merge', 'return' => self::FORUM])->assertRedirect('/mod/threads/merge?');
        $started = $this->thread($garden)['created_at'];
        $admin->post($merge->location(), ['target' => (string) $heated])->assertRedirect();
        $row = $this->thread($heated);
        self::assertSame([1, $started, $started], [(int) $row['is_sunk'], $row['created_at'], $row['bumped_at']]);
        self::assertSame(['Holiday photos', 'Heated argument'], $this->titles($jonas, self::FORUM));

        // Its latest reply deleted and restored: still in its place.
        $last = (int) $row['last_post_id'];
        $admin->post("/posts/{$last}/delete", ['reason' => 'Heat'])->assertRedirect();
        $admin->post("/posts/{$last}/restore")->assertRedirect();
        self::assertSame([$started, $last], [$this->thread($heated)['bumped_at'], (int) $this->thread($heated)['last_post_id']]);
        self::assertSame($photos, (int) $this->node(self::GENERAL)['last_thread_id']);
    }

    public function testTheApiTellsWhichThreadsAreSunk(): void
    {
        $mira = $this->memberClient('Mira');
        [, $heated] = $this->threeThreads($mira);
        $this->adminClient()->post("/threads/{$heated}/moderate", ['action' => 'sink'])->assertRedirect();
        $id = (int) $this->scalar("SELECT id FROM users WHERE username = 'Mira'");
        $key = $this->app()->container->get(ApiKeys::class)->create('Test key', $id, [ApiScope::Read], 0, 1)[0];
        $threads = $this->newClient()->get('/api/v1/forums/' . self::GENERAL . '/threads', ['Authorization' => 'Bearer ' . $key])->assertOk()->json()['data'];
        self::assertSame(['Holiday photos' => false, 'Heated argument' => true, 'Garden plans' => false], array_column($threads, 'is_sunk', 'title'));
    }

    /**
     * @return array{0: int, 1: int, 2: int} garden, heated, photos: started in this order
     */
    private function threeThreads(TestClient $client): array
    {
        return [$this->startThread($client, 'Garden plans'), $this->startThread($client, 'Heated argument'), $this->startThread($client, 'Holiday photos')];
    }

    /**
     * @return list<int>
     */
    private function sunk(int ...$threads): array
    {
        return array_values(array_map(fn (int $id): int => (int) $this->thread($id)['is_sunk'], $threads));
    }

    /** How many forums the index marks as unread for the client's member. */
    private function unreadForums(TestClient $client): int
    {
        return substr_count($client->get('/')->assertOk()->body(), 'class="node is-unread');
    }

    /**
     * The titles of the threads a page lists, in its order.
     *
     * @return list<string>
     */
    private function titles(TestClient $client, string $path): array
    {
        preg_match_all('~<li class="thread-row.*?<a href="/threads/\d+/[^"]*">([^<]+)~s', $client->get($path)->assertOk()->body(), $found);
        return $found[1];
    }
}
