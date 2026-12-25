<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Mail\Message;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\User\SystemGroup;

/**
 * Bookmarks, ignoring members and watching forums.
 */
final class MemberToolsTest extends ForumTestCase
{
    public function testMembersBookmarkThreadsAndPosts(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($jonas, 'Great reading list', 'Here are my favourite books.');
        $reply = $this->reply($jonas, $thread, 'Also: The Pragmatic Programmer.');
        $first = (int) $this->thread($thread)['first_post_id'];

        $mira->post("/posts/{$first}/bookmark")->assertRedirect("/posts/{$first}");
        $json = $mira->postJson("/posts/{$reply}/bookmark")->assertOk()->json();
        self::assertTrue($json['bookmarked']);
        $mira->post("/account/bookmarks/{$reply}/note", ['note' => "  Buy this one\u{202E}  "])->assertRedirect('/account/bookmarks');

        $list = $mira->get('/account/bookmarks')->assertOk();
        $list->assertSee('Great reading list')->assertSee('Here are my favourite books.')->assertSee('Post by Jonas')->assertSee('value="Buy this one"');
        $this->view($mira, $thread)->assertSee('aria-pressed="true" data-label-on="Bookmarked"');

        self::assertFalse($mira->postJson("/posts/{$first}/bookmark")->assertOk()->json()['bookmarked']);
        self::assertSame([$reply], array_map(intval(...), static::$db->column('SELECT post_id FROM bookmarks')));
        $this->newClient()->post("/posts/{$reply}/bookmark")->assertRedirect('/login');
    }

    public function testBookmarksOfPostsThatDisappearStayButShowNothing(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($jonas);
        $reply = $this->reply($jonas, $thread, 'Secret recipe inside');
        $mira->post("/posts/{$reply}/bookmark");
        $admin = $this->adminClient();

        $admin->post("/posts/{$reply}/delete")->assertRedirect();
        $mira->get('/account/bookmarks')->assertSee('This post is no longer available to you.')->assertDontSee('Secret recipe inside');

        $admin->post("/posts/{$reply}/delete", ['hard' => '1'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM bookmarks'));
    }

    public function testPostsYouCannotSeeCannotBeBookmarked(): void
    {
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($jonas);
        $first = (int) $this->thread($thread)['first_post_id'];
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Registered->value, self::GENERAL, ['forum.view' => PermissionValue::Never]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();

        $this->memberClient('Mira')->post("/posts/{$first}/bookmark")->assertStatus(404);
    }

    public function testPostsOfIgnoredMembersAreCollapsed(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira);
        $this->reply($jonas, $thread, 'Something Mira does not want to read');

        $mira->post('/members/' . $this->userId('Jonas') . '/ignore')->assertRedirect('/members/');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_ignores'));

        $page = $this->view($mira, $thread);
        $page->assertSee('<details class="ignored-post"')->assertSee('Post by Jonas, whom you ignore.')->assertSee('Something Mira does not want to read');
        $this->view($this->memberClient('Ken'), $thread)->assertDontSee('class="ignored-post"');
        $mira->follow($mira->get('/members/' . $this->userId('Jonas')))->assertSee('Stop ignoring');
    }

    public function testIgnoredMembersCannotReachYou(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Mira watches this');
        // Authors watch their threads automatically; ask for e-mails too.
        $this->app()->container->get(\Inferno\Forum\WatchService::class)->watch($this->userId('Mira'), $thread, true);
        $mira->post('/members/' . $this->userId('Jonas') . '/ignore');
        $miraPost = (int) $this->thread($thread)['first_post_id'];

        $jonas->post('/conversations/add', ['recipients' => 'Mira', 'title' => 'Hello', 'message' => 'Hi there'])->assertRedirect('/conversations/add');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM conversations'));

        $jonas->postJson("/posts/{$miraPost}/react", ['reaction_id' => 1])->assertOk();
        $this->reply($jonas, $thread, "[quote=Mira post={$miraPost}]Hi[/quote] @Mira look");

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ?', [$this->userId('Mira')]));
        self::assertSame([], array_filter($this->mail->messages, static fn (Message $m): bool => $m->to === 'mira@example.test'));

        // Ken, whom Mira does not ignore, still reaches her.
        $this->reply($this->memberClient('Ken'), $thread, 'Ken here');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'reply'", [$this->userId('Mira')]));
    }

    public function testStaffAndYourselfCannotBeIgnored(): void
    {
        $mira = $this->memberClient('Mira');

        $mira->post('/members/1/ignore')->assertRedirect('/members/1');
        $mira->post('/members/' . $this->userId('Mira') . '/ignore')->assertRedirect();
        $mira->post('/account/ignored', ['username' => 'Admin'])->assertRedirect('/account/ignored');
        $mira->get('/account/ignored')->assertSee('Admin is a member of staff and cannot be ignored.');
        $mira->post('/account/ignored', ['username' => 'Nobody'])->assertRedirect();

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_ignores'));
        $mira->follow($mira->get('/members/1'))->assertDontSee('/members/1/ignore');
    }

    public function testTheIgnoreListCanBeManagedInTheAccount(): void
    {
        $mira = $this->memberClient('Mira');
        $this->createMember('Jonas');

        $mira->post('/account/ignored', ['username' => 'jonas'])->assertRedirect('/account/ignored');
        $mira->get('/account/ignored')->assertOk()->assertSee('Jonas')->assertSee('Stop ignoring');

        $mira->post('/account/ignored/' . $this->userId('Jonas') . '/remove')->assertRedirect('/account/ignored');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_ignores'));
    }

    public function testWatchingAForumForNewThreads(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread', 'email' => '1'])->assertRedirect('/forums/' . self::GENERAL);
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertSee('Watching');

        $thread = $this->startThread($jonas, 'Fresh topic');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'forum_thread'", [$this->userId('Mira')]));
        $mail = array_values(array_filter($this->mail->messages, static fn (Message $m): bool => $m->to === 'mira@example.test'));
        self::assertCount(1, $mail);
        self::assertSame('General Discussion: new thread “Fresh topic”', $mail[0]->subject);

        $this->reply($jonas, $thread, 'A reply nobody asked about');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'reply'", [$this->userId('Mira')]));
        $mira->get('/alerts')->assertSee('Jonas started the thread “Fresh topic” in General Discussion.');
    }

    public function testWatchingAForumForEveryMessage(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'message']);
        $thread = $this->startThread($jonas, 'Busy thread');

        $this->reply($jonas, $thread, 'First reply');
        $this->reply($jonas, $thread, 'Second reply');

        // One alert per thread until Mira looks at it, as for watched threads.
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'reply'", [$this->userId('Mira')]));
        self::assertSame([], array_filter($this->mail->messages, static fn (Message $m): bool => $m->to === 'mira@example.test'));
    }

    public function testForumWatchersWhoCannotReadTheForumHearNothing(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'thread']);
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Registered->value, self::GENERAL, ['forum.view_threads' => PermissionValue::Never]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();

        $this->startThread($this->adminClient(), 'Staff only now');

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM alerts WHERE user_id = ?', [$this->userId('Mira')]));
    }

    public function testWatchedForumsAreListedAndCanBeUnwatched(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => 'message', 'email' => '1']);

        $mira->get('/account/watched')->assertOk()->assertSee('Watched forums')->assertSee('General Discussion')->assertSee('New threads and replies · e-mail');

        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => '', 'return' => '/account/watched'])->assertRedirect('/account/watched');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM node_watches'));
        $mira->post('/forums/' . self::GENERAL . '/watch', ['notify_on' => '', 'return' => 'https://evil.example/'])->assertRedirect('/forums/' . self::GENERAL);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }

    private function view(\Inferno\Tests\Support\TestClient $client, int $thread): \Inferno\Tests\Support\TestResponse
    {
        return $client->follow($client->get("/threads/{$thread}"))->assertOk();
    }
}
