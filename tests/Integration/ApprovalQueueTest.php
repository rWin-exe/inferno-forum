<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Auth\ActingMember;
use Inferno\Forum\PostRepository;
use Inferno\Forum\ThreadRepository;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Moderation\ModerationService;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;

/**
 * The approval queue: what waits, for how long and why, decided one by one
 * or several at once, and what authors hear about it.
 */
final class ApprovalQueueTest extends ForumTestCase
{
    private const int OFF_TOPIC = 7;

    public function testTheQueueShowsEverythingThatWaitsLongestFirstWithItsReason(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Garden talk', 'What grows well in shade?');
        $this->settings()->save(['filtered_words' => 'casino', 'filtered_words_action' => 'moderate', 'new_member_max_links' => 1]);
        $filtered = $this->waitingReply($mira, $thread, 'Come and visit my casino');
        $links = $this->waitingReply($mira, $thread, 'See https://a.example/ and https://b.example/ and https://c.example/');
        static::$db->update('nodes', ['moderate_threads' => 1], ['id' => self::OFF_TOPIC]);
        $jonas = $this->memberClient('Jonas');
        $waiting = $this->startThread($jonas, 'Hello, I am new', "A **long** introduction.\n\n" . str_repeat('I like trains. ', 120), self::OFF_TOPIC);
        $first = (int) $this->thread($waiting)['first_post_id'];
        self::assertSame(['filter:casino', 'links:3', 'forum'], $this->reasons($filtered, $links, $first));

        $admin = $this->adminClient();
        $queue = $admin->get('/mod/approvals')->assertOk()
            ->assertSee('Contains the filtered word “casino”.')
            ->assertSee('A new member’s message with 3 links.')
            ->assertSee('New messages in this forum wait for approval.')
            ->assertSee('Come and visit my casino')
            // Long messages are folded, but complete.
            ->assertSee('Show the whole message')
            ->assertSee('<strong>long</strong> introduction.')
            ->assertSee('No messages yet');
        self::assertSame([$filtered, $links, $first], $this->entries($queue), 'What has waited longest comes first.');

        self::assertSame([$first], $this->entries($admin->get('/mod/approvals?filter=threads')));
        self::assertSame([$filtered, $links], $this->entries($admin->get('/mod/approvals?filter=replies')));
        self::assertSame([], $this->entries($admin->get('/mod/approvals?filter=reported')->assertSee('Nothing that matches is waiting.')));
        self::assertSame([$first], $this->entries($admin->get('/mod/approvals?forum=' . self::OFF_TOPIC)));
        self::assertSame([$filtered, $links], $this->entries($admin->get('/mod/approvals?filter=nonsense&forum=' . self::GENERAL)));

        // The same number everywhere.
        $admin->get('/mod')->assertSee('3 entries wait for a decision.')->assertSee('Moderation (3 things wait)');
        $admin->get('/admin')->assertSee('href="/mod/approvals"');

        // In the thread, those who decide read the reason; the author does not.
        $admin->follow($admin->get("/posts/{$filtered}"))->assertSee('Contains the filtered word');
        $admin->follow($admin->get("/threads/{$waiting}"))->assertSee('New messages in this forum wait for approval.')->assertSee('/mod/approvals/reject?ids=' . $first);
        $mira->follow($mira->get("/posts/{$filtered}"))->assertSee('Come and visit my casino')->assertDontSee('Contains the filtered word');
        $jonas->get('/mod/approvals')->assertStatus(403);
        $this->newClient()->get('/mod/approvals')->assertRedirect('/login');
    }

    /**
     * Until someone decides, only the author and those who decide see it, and
     * both find it where it will appear, also behind a page that is full.
     */
    public function testAuthorsFindWhatTheyWroteWhileItWaits(): void
    {
        $this->settings()->save(['posts_per_page' => 5]);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Garden talk', 'What grows well in shade?');
        for ($i = 1; $i <= 4; $i++) {
            $last = $this->reply($mira, $thread, "Reply number {$i}");
        }
        static::$db->update('nodes', ['moderate_threads' => 1, 'moderate_replies' => 1], ['id' => self::GENERAL]);

        // From the last page the reply joins the page, marked as waiting.
        $data = $jonas->postJson("/threads/{$thread}/reply", ['message' => 'Ferns do', 'last_page' => '1', 'after' => $last ?? 0])->assertOk()->json();
        $this->pass();
        self::assertTrue($data['moderated']);
        self::assertStringContainsString('Ferns do', (string) $data['html']);
        self::assertStringContainsString('awaiting moderator approval', (string) $data['html']);
        self::assertSame($data['post_id'], $data['last_id']);
        $post = (int) $data['post_id'];

        // The thread's five visible posts fill its only page; what waits comes behind them.
        $jonas->get("/posts/{$post}")->assertRedirect("/threads/{$thread}/garden-talk#post-{$post}");
        $jonas->get("/threads/{$thread}/garden-talk")->assertOk()->assertSee('Ferns do')->assertSee('awaiting moderator approval');
        $this->adminClient()->get("/threads/{$thread}/garden-talk")->assertOk()->assertSee('Ferns do');
        $mira->get("/threads/{$thread}/garden-talk")->assertOk()->assertSee('Reply number 4')->assertDontSee('Ferns do');
        $this->newClient()->get("/threads/{$thread}/garden-talk")->assertOk()->assertDontSee('Ferns do');

        // From an earlier page the author is taken to it.
        $data = $jonas->postJson("/threads/{$thread}/reply", ['message' => 'So does ivy'])->assertOk()->json();
        $this->pass();
        self::assertSame([true, "/posts/{$data['post_id']}"], [$data['moderated'], $data['redirect']]);

        // A new thread is in its author's list of the forum, and in nobody else's.
        $waiting = $this->startThread($jonas, 'Ferns, a love story', 'It began in a dark corner.');
        $jonas->get('/forums/' . self::GENERAL . '/general-discussion')->assertOk()->assertSee('Ferns, a love story')->assertSee('Awaiting approval');
        $mira->get('/forums/' . self::GENERAL . '/general-discussion')->assertOk()->assertDontSee('Ferns, a love story');
        $this->newClient()->get('/forums/' . self::GENERAL . '/general-discussion')->assertOk()->assertDontSee('Ferns, a love story');
        self::assertSame(1, substr_count($this->adminClient()->get('/forums/' . self::GENERAL . '/general-discussion')->body(), '>Ferns, a love story'));

        // Approved, everything is where it belongs, once.
        $admin = $this->adminClient();
        $admin->post('/mod/approvals', ['ids' => [$post, (int) $data['post_id'], (int) $this->thread($waiting)['first_post_id']], 'action' => 'approve'])->assertRedirect();
        $page = $jonas->get("/threads/{$thread}/garden-talk?page=2")->assertOk()->assertSee('Ferns do')->assertSee('So does ivy')->assertDontSee('awaiting moderator approval');
        self::assertSame(1, substr_count($page->body(), 'id="post-' . $post . '"'));
        self::assertSame(1, substr_count($jonas->get('/forums/' . self::GENERAL . '/general-discussion')->body(), '>Ferns, a love story'));
    }

    public function testApprovingAndRejectingFromTheQueueNeedsOnlyTheRightToApprove(): void
    {
        static::$db->update('nodes', ['moderate_threads' => 1, 'moderate_replies' => 1], ['id' => self::GENERAL]);
        static::$db->update('nodes', ['moderate_threads' => 1], ['id' => self::OFF_TOPIC]);
        $mira = $this->memberClient('Mira');
        $good = $this->startThread($mira, 'Good thread', 'Worth reading');
        $bad = $this->startThread($mira, 'Bad thread', 'Not worth reading');
        $elsewhere = $this->startThread($mira, 'Elsewhere', 'In another forum', self::OFF_TOPIC);
        [$goodPost, $badPost, $otherPost] = array_map(fn (int $id): int => (int) $this->thread($id)['first_post_id'], [$good, $bad, $elsewhere]);

        $ken = $this->approver('Ken', self::GENERAL);
        $queue = $ken->get('/mod/approvals')->assertSee('Worth reading')->assertDontSee('In another forum');
        self::assertSame([$goodPost, $badPost], $this->entries($queue));
        $ken->get('/mod')->assertOk()->assertSee('2 entries wait for a decision.');
        // Whoever decides on it may open it, too.
        $ken->follow($ken->get("/threads/{$good}"))->assertOk()->assertSee('Worth reading');

        $ken->post('/mod/approvals', ['ids' => [$goodPost], 'action' => 'approve', 'return' => '/mod/approvals?filter=threads'])->assertRedirect('/mod/approvals?filter=threads');
        self::assertSame('visible', $this->thread($good)['state']);
        self::assertSame('', $this->scalar('SELECT hold_reason FROM posts WHERE id = ?', [$goodPost]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'approved'"));

        $ken->post('/mod/approvals/reject', ['ids' => [$badPost], 'reason' => 'Please write more than one line.', 'tell_author' => '1'])->assertRedirect('/mod/approvals');
        self::assertSame('deleted', $this->thread($bad)['state']);
        self::assertSame('Please write more than one line.', $this->scalar("SELECT reason FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$bad]));
        $log = $this->row('SELECT username, action, content_title FROM moderation_log WHERE content_id = ? AND content_type = ?', [$bad, 'thread']) ?? [];
        self::assertSame(['Ken', 'thread_reject', 'Bad thread'], [$log['username'], $log['action'], $log['content_title']]);
        $mira->get('/alerts')->assertSee('Your thread “Bad thread” was not approved. Reason: Please write more than one line.')->assertDontSee('Ken');

        // Nothing outside the forum they approve in, and no other moderation.
        $ken->post('/mod/approvals', ['ids' => [$otherPost], 'action' => 'approve']);
        $ken->post('/mod/approvals/reject', ['ids' => [$otherPost]]);
        self::assertSame('moderated', $this->thread($elsewhere)['state']);
        $ken->post("/posts/{$goodPost}/delete")->assertStatus(403);
        $ken->get('/mod/approvals')->assertSee('Nothing is waiting for approval.');
        $mira->post('/mod/approvals', ['ids' => [$otherPost], 'action' => 'approve'])->assertStatus(403);
        $mira->post('/mod/approvals/reject', ['ids' => [$otherPost]])->assertStatus(403);

        // Whoever restores deleted threads can bring it back, and the author is not left with old news.
        $sent = (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'rejected'");
        self::assertSame(1, $sent);
        static::$db->update('alerts', ['viewed_at' => 0], ['alert_type' => 'rejected']);
        $this->adminClient()->post("/threads/{$bad}/moderate", ['action' => 'restore'])->assertRedirect();
        self::assertSame('visible', $this->thread($bad)['state']);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'rejected'"));
    }

    public function testSeveralEntriesAreDecidedAtOnceAndLateDecisionsAreSkipped(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Garden talk');
        static::$db->update('nodes', ['moderate_replies' => 1], ['id' => self::GENERAL]);
        $posts = [
            $this->waitingReply($mira, $thread, 'First waiting reply'),
            $this->waitingReply($mira, $thread, 'Second waiting reply'),
            $this->waitingReply($jonas, $thread, 'Third waiting reply'),
            $this->waitingReply($jonas, $thread, 'Fourth waiting reply'),
        ];
        $admin = $this->adminClient();
        $admin->post('/mod/approvals', ['action' => 'approve'])->assertRedirect('/mod/approvals');
        $admin->get('/mod/approvals')->assertSee('Nothing is selected.');

        $admin->post('/mod/approvals', ['ids' => [$posts[3]], 'action' => 'approve']);
        $admin->get('/mod/approvals')->assertSee('1 entry approved.');

        // Rejecting several asks once more, with one reason for all.
        $page = $admin->post('/mod/approvals', ['ids' => $posts, 'action' => 'reject', 'return' => '/mod/approvals?filter=replies'])->assertRedirect('/mod/approvals/reject');
        $confirm = $admin->follow($page)->assertSee('Reject 3 entries')->assertSee('Second waiting reply')->assertDontSee('Fourth waiting reply')->assertSee('/mod/approvals?filter=replies');
        self::assertStringContainsString('name="tell_author" value="1" checked', $confirm->body());
        $admin->post('/mod/approvals/reject', ['ids' => $posts, 'reason' => 'Off topic', 'tell_author' => '1', 'return' => '/mod/approvals?filter=replies'])->assertRedirect('/mod/approvals?filter=replies');
        $admin->get('/mod/approvals')->assertSee('3 entries rejected; 1 skipped (already decided, or not allowed).');
        self::assertSame(['deleted', 'deleted', 'deleted', 'visible'], array_map(fn (int $id): string => (string) $this->scalar('SELECT state FROM posts WHERE id = ?', [$id]), $posts));
        self::assertSame(3, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'post_reject'"));

        // One alert for each member, however many of their posts it was.
        $mira->get('/alerts')->assertSee('2 of your posts in “Garden talk” were not approved. Reason: Off topic');
        $jonas->get('/alerts')->assertSee('Your post in “Garden talk” was not approved. Reason: Off topic');
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'rejected'"));

        // Everything is decided: an old link says so.
        $admin->get('/mod/approvals/reject?ids=' . implode(',', $posts) . '&return=/mod/approvals')->assertRedirect('/mod/approvals');
        $admin->get('/mod/approvals')->assertSee('Someone else has decided on this meanwhile.');
    }

    /** Both moderators had the page open: what the first decided stands, and counts once. */
    public function testTwoModeratorsDecidingAtTheSameMomentCountOnce(): void
    {
        static::$db->update('nodes', ['moderate_threads' => 1, 'moderate_replies' => 1], ['id' => self::GENERAL]);
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Garden talk');
        $container = $this->app()->container;
        $keeper = $container->get(ActingMember::class)->visitor(1) ?? self::fail('No visitor');
        $moderation = $container->get(ModerationService::class);

        // Each decision starts from the thread and the post as they were before the other's.
        $before = $container->get(ThreadRepository::class)->find($thread) ?? self::fail('No thread');
        $moderation->approveThread($keeper, $before);
        $this->assertTooLate(static fn () => $moderation->approveThread($keeper, $before));
        $this->assertTooLate(static fn () => $moderation->deleteThread($keeper, $before, false, 'Too late'));
        self::assertSame(['visible', 1], [$this->thread($thread)['state'], (int) $this->node(self::GENERAL)['thread_count']]);

        $waiting = $this->waitingReply($mira, $thread, 'Ferns do');
        $shown = $container->get(ThreadRepository::class)->find($thread) ?? self::fail('No thread');
        $post = $container->get(PostRepository::class)->find($waiting) ?? self::fail('No post');
        $moderation->reject($keeper, $post, $shown, 'Off topic');
        $this->assertTooLate(static fn () => $moderation->approvePost($keeper, $post, $shown));
        $this->assertTooLate(static fn () => $moderation->reject($keeper, $post, $shown, 'Off topic as well'));
        self::assertSame('deleted', $this->scalar('SELECT state FROM posts WHERE id = ?', [$waiting]));
        self::assertSame('Off topic', $this->scalar("SELECT reason FROM deletion_log WHERE content_type = 'post' AND content_id = ?", [$waiting]));

        // Logged and announced once each.
        self::assertSame(['thread_approve', 'post_reject'], array_column(static::$db->select('SELECT action FROM moderation_log ORDER BY id'), 'action'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'approved'"));
    }

    public function testALongQueueHasPages(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Garden talk');
        static::$db->update('nodes', ['moderate_replies' => 1], ['id' => self::GENERAL]);
        $posts = [];
        for ($i = 1; $i <= 21; $i++) {
            $posts[] = $this->waitingReply($mira, $thread, "Waiting reply number {$i}");
        }
        $admin = $this->adminClient();
        self::assertSame(array_slice($posts, 0, 20), $this->entries($admin->get('/mod/approvals')->assertSee('/mod/approvals?page=2')));
        self::assertSame([$posts[20]], $this->entries($admin->get('/mod/approvals?page=2')));

        // The last entry of the last page decided, the page before it follows.
        $admin->post('/mod/approvals', ['ids' => [$posts[20]], 'action' => 'approve', 'return' => '/mod/approvals?page=2'])->assertRedirect('/mod/approvals?page=2');
        self::assertCount(20, $this->entries($admin->get('/mod/approvals?page=2')));
    }

    public function testSearchEnginesHearOfARejectedThreadOnlyIfItWasPublicBefore(): void
    {
        static::$db->update('nodes', ['moderate_threads' => 1], ['id' => self::GENERAL]);
        $mira = $this->memberClient('Mira');
        $never = $this->startThread($mira, 'Never public');
        static::$db->update('nodes', ['moderate_threads' => 0], ['id' => self::GENERAL]);
        $public = $this->startThread($mira, 'Public until it was reported');
        $post = (int) $this->thread($public)['first_post_id'];
        $this->settings()->save(['report_hold_threshold' => 1, 'report_hold_min_messages' => 0, 'report_hold_min_days' => 0]);
        $this->memberClient('Jonas')->post("/posts/{$post}/report", ['reason' => 'This breaks the rules'])->assertRedirect();
        self::assertSame('moderated', $this->thread($public)['state']);

        $admin = $this->adminClient();
        $queue = $admin->get('/mod/approvals?filter=reported')->assertSee('Held after reports');
        self::assertSame([$post], $this->entries($queue));
        $admin->post('/mod/approvals/reject', ['ids' => [$post, (int) $this->thread($never)['first_post_id']]])->assertRedirect();
        self::assertSame(
            [$never => [], $public => ['public' => true]],
            array_map(
                static fn (mixed $details): array => array_diff_key((array) json_decode((string) $details, true), ['reason' => 1]),
                static::$db->pairs("SELECT content_id, details FROM moderation_log WHERE action = 'thread_reject' ORDER BY content_id"),
            ),
        );
        // The hold is over with it: restored, the thread can be held again.
        self::assertSame(0, (int) $this->scalar('SELECT held_at FROM reports WHERE content_id = ?', [$post]));
        // Nobody asked for the author to be told.
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'rejected'"));
    }

    public function testModeratorsTellAuthorsWhatTheyDeletedAndWhy(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Garden talk');
        $jonas = $this->memberClient('Jonas');
        [$one, $two, $three] = [$this->reply($jonas, $thread, 'One'), $this->reply($jonas, $thread, 'Two'), $this->reply($jonas, $thread, 'Three')];
        $admin = $this->adminClient();
        // What moderators decided reaches members who ignore them.
        $jonas->post('/account/ignored', ['username' => 'Admin']);

        $admin->post("/posts/{$one}/delete", ['reason' => 'Insults', 'tell_author' => '1'])->assertRedirect();
        $jonas->get('/alerts')->assertSee('Your post in “Garden talk” was removed. Reason: Insults');
        $jonas->get('/alerts/' . $this->lastAlert('Jonas') . '/go')->assertRedirect("/threads/{$thread}");
        // Deleted for good afterwards: said once, and the alert stays.
        $admin->post("/posts/{$one}/delete", ['hard' => '1', 'tell_author' => '1'])->assertRedirect();
        self::assertSame(1, $this->told('Jonas'));

        // Without the tick nobody hears of it; one's own posts are never news.
        $admin->post("/posts/{$two}/delete", ['reason' => 'Quietly'])->assertRedirect();
        $own = $this->reply($admin, $thread, 'By the team');
        $admin->post("/posts/{$own}/delete", ['tell_author' => '1'])->assertRedirect();
        $jonas->post("/posts/{$three}/delete", ['tell_author' => '1'])->assertRedirect();
        self::assertSame([1, 0], [$this->told('Jonas'), $this->told('Admin')]);

        // Several at once, for good, in one alert; a whole thread leads to its forum.
        [$four, $five] = [$this->reply($jonas, $thread, 'Four'), $this->reply($jonas, $thread, 'Five')];
        $admin->post("/mod/posts/delete?thread={$thread}&ids={$four},{$five}", ['reason' => 'Off topic', 'hard' => '1', 'tell_author' => '1'])->assertRedirect();
        $jonas->get('/alerts')->assertSee('2 of your posts in “Garden talk” were removed. Reason: Off topic');
        $admin->post("/mod/threads/delete?ids={$thread}", ['tell_author' => '1'])->assertRedirect();
        $mira->get('/alerts')->assertSee('Your thread “Garden talk” was removed.')->assertDontSee('Reason:');
        $mira->get('/alerts/' . $this->lastAlert('Mira') . '/go')->assertRedirect('/forums/' . self::GENERAL);
        self::assertSame([2, 1], [$this->told('Jonas'), $this->told('Mira')]);
    }

    private function assertTooLate(\Closure $decide): void
    {
        try {
            $decide();
        } catch (ForbiddenException $e) {
            self::assertSame('Someone else has decided on this meanwhile.', $e->getMessage());
            return;
        }
        self::fail('A decision that came too late was taken.');
    }

    private function settings(): Settings
    {
        return $this->app()->container->get(Settings::class);
    }

    /** A reply that waits for approval; its id. */
    private function waitingReply(TestClient $client, int $thread, string $message): int
    {
        $id = $this->reply($client, $thread, $message);
        self::assertSame('moderated', $this->scalar('SELECT state FROM posts WHERE id = ?', [$id]));
        return $id;
    }

    /** A member who may approve in one forum, and moderate nothing else. */
    private function approver(string $name, int $node): TestClient
    {
        $client = $this->memberClient($name);
        $container = $this->app()->container;
        $group = static::$db->insert('user_groups', ['title' => 'Approvers', 'display_priority' => 10, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        $container->get(PermissionService::class)->saveEntries($group, $node, ['forum_mod.approve' => PermissionValue::Allow]);
        $container->get(UserRepository::class)->setGroups((int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]), SystemGroup::Registered->value, [$group]);
        $container->get(PermissionService::class)->rebuildAll();
        return $client;
    }

    /**
     * @return list<string>
     */
    private function reasons(int ...$posts): array
    {
        return array_values(array_map(fn (int $id): string => (string) $this->scalar('SELECT hold_reason FROM posts WHERE id = ?', [$id]), $posts));
    }

    /**
     * The entries a page of the queue shows, in order.
     *
     * @return list<int>
     */
    private function entries(TestResponse $page): array
    {
        preg_match_all('/data-approval="(\d+)"/', $page->assertOk()->body(), $matches);
        return array_map(intval(...), $matches[1]);
    }

    private function lastAlert(string $name): int
    {
        return (int) $this->scalar('SELECT MAX(id) FROM alerts WHERE user_id = (SELECT id FROM users WHERE username = ?)', [$name]);
    }

    /** How many alerts about deleted posts or threads a member got. */
    private function told(string $name): int
    {
        return (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'deleted' AND user_id = (SELECT id FROM users WHERE username = ?)", [$name]);
    }
}
