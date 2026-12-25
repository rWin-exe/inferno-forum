<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Time\Duration;

/**
 * A thread announced beyond its own forum: in chosen forums or in all of
 * them, from a start until an end, for readers who may read it.
 */
final class AnnouncementsTest extends ForumTestCase
{
    private const int INTRODUCTIONS = 3;
    private const int SHOWCASE = 6;
    private const int OFF_TOPIC = 7;
    public function testAnnouncedInChosenForumsUntilItsEnd(): void
    {
        $admin = $this->adminClient();
        $thread = $this->startThread($admin, 'Community meetup in May', 'Join us!');
        $admin->follow($admin->get("/threads/{$thread}"))->assertSee("/threads/{$thread}/announce");
        $admin->get("/threads/{$thread}/announce")->assertOk()->assertSee('name="forums[]" value="' . self::SHOWCASE . '"')->assertSee('value="all"');

        $admin->post("/threads/{$thread}/announce", [
            'scope' => 'forums',
            'forums' => [self::SHOWCASE, self::OFF_TOPIC],
            'starts_at' => $this->field(0),
            'ends_at' => $this->field(86_400),
        ])->assertRedirect("/threads/{$thread}/");

        // Listed above the pinned threads there, marked, with a link to where it lives.
        $mira = $this->memberClient('Mira');
        $showcase = $mira->follow($mira->get('/forums/' . self::SHOWCASE))->assertOk()->assertSee('Community meetup in May')->assertSee('Announcement');
        $showcase->assertSee('class="thread-row__forum" href="/forums/' . self::GENERAL . '/general-discussion"');
        $mira->follow($mira->get('/forums/' . self::OFF_TOPIC))->assertSee('Community meetup in May');
        $mira->follow($mira->get('/forums/' . self::QUESTIONS))->assertDontSee('Community meetup in May');
        // In its own forum it is an ordinary thread.
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertSee('Community meetup in May')->assertDontSee('Announcement</span>');

        // The form shows what is set; the log records it.
        $admin->get("/threads/{$thread}/announce")->assertSee('Announced in 2 other forums,')->assertSee('value="' . $this->field(86_400) . '"');
        self::assertSame('thread_announce', $this->scalar('SELECT action FROM moderation_log WHERE content_id = ? ORDER BY id DESC', [$thread]));

        // A forum that is deleted takes its announcements with it.
        $admin->post('/admin/nodes/' . self::OFF_TOPIC . '/delete')->assertRedirect('/admin/nodes');
        self::assertSame([self::SHOWCASE], static::$db->ints('SELECT node_id FROM thread_announcements WHERE thread_id = ?', [$thread]));

        // After its end it is gone.
        $this->clock->advance(Duration::fromSeconds(86_401));
        $mira->follow($mira->get('/forums/' . self::SHOWCASE))->assertDontSee('Community meetup in May');
    }

    public function testAnnouncedInEveryForumFromAStartUntilEnded(): void
    {
        $admin = $this->adminClient();
        $thread = $this->startThread($admin, 'New board rules', 'Please read them.');
        $admin->post("/threads/{$thread}/announce", ['scope' => 'all', 'starts_at' => $this->field(3600), 'ends_at' => ''])->assertRedirect();
        // The form's fields hold whole minutes.
        self::assertSame([0, intdiv($this->clock->timestamp() + 3600, 60) * 60, 0], array_map(intval(...), array_values($this->row('SELECT node_id, starts_at, ends_at FROM thread_announcements WHERE thread_id = ?', [$thread]) ?? [])));

        $mira = $this->memberClient('Mira');
        $mira->follow($mira->get('/forums/' . self::QUESTIONS))->assertDontSee('New board rules');
        $this->clock->advance(Duration::fromSeconds(3600));
        foreach ([self::INTRODUCTIONS, self::SHOWCASE, self::QUESTIONS] as $forum) {
            $mira->follow($mira->get('/forums/' . $forum))->assertSee('New board rules');
        }
        $admin->get("/threads/{$thread}/announce")->assertSee('Announced in every forum,')->assertSee('with no end.');

        $admin->post("/threads/{$thread}/announce/end")->assertRedirect("/threads/{$thread}/");
        $mira->follow($mira->get('/forums/' . self::QUESTIONS))->assertDontSee('New board rules');
        self::assertNull($this->row('SELECT 1 FROM thread_announcements WHERE thread_id = ?', [$thread]));
        self::assertSame('thread_announce_end', $this->scalar('SELECT action FROM moderation_log WHERE content_id = ? ORDER BY id DESC', [$thread]));
    }

    public function testOnlyThoseWhoMayPinThreadsThereAnnounceThem(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Please announce my thread', 'It matters.');
        $mira->follow($mira->get("/threads/{$thread}"))->assertDontSee("/threads/{$thread}/announce");
        $mira->get("/threads/{$thread}/announce")->assertStatus(403);
        $mira->post("/threads/{$thread}/announce", ['scope' => 'forums', 'forums' => [self::SHOWCASE]])->assertStatus(403);

        // Who may pin threads in General Discussion only may not announce them elsewhere.
        $permissions = $this->app()->container->get(PermissionService::class);
        $helper = $this->memberClient('Ken');
        $ken = (int) $this->scalar('SELECT id FROM users WHERE username = ?', ['Ken']);
        $group = static::$db->insert('user_groups', ['title' => 'General helpers', 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        $this->app()->container->get(UserRepository::class)->setGroups($ken, SystemGroup::Registered->value, [$group]);
        $permissions->saveEntries($group, self::GENERAL, ['forum_mod.stick' => PermissionValue::Allow]);
        $permissions->rebuildAll();
        $helper->get("/threads/{$thread}/announce")->assertOk()->assertSee('You may not pin threads here.')->assertDontSee('value="all"');
        $helper->post("/threads/{$thread}/announce", ['scope' => 'forums', 'forums' => [self::SHOWCASE]])->assertRedirect();
        $helper->get("/threads/{$thread}/announce")->assertSee('Choose at least one forum where you may pin threads.');
        $helper->post("/threads/{$thread}/announce", ['scope' => 'all'])->assertStatus(403);
        self::assertNull($this->row('SELECT 1 FROM thread_announcements WHERE thread_id = ?', [$thread]));

        // An end before the start is refused.
        $admin = $this->adminClient();
        $admin->post("/threads/{$thread}/announce", ['scope' => 'forums', 'forums' => [self::SHOWCASE], 'starts_at' => $this->field(7200), 'ends_at' => $this->field(3600)])->assertRedirect();
        $admin->get("/threads/{$thread}/announce")->assertSee('Choose an end after the start, in the future.');
        self::assertNull($this->row('SELECT 1 FROM thread_announcements WHERE thread_id = ?', [$thread]));
    }

    public function testReadersWhoMayNotReadTheThreadDoNotSeeItAnnounced(): void
    {
        $admin = $this->adminClient();
        $thread = $this->startThread($admin, 'Team-only plans', 'Not for everyone.', self::OFF_TOPIC);
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, self::OFF_TOPIC, ['forum.view' => PermissionValue::Deny]);
        $permissions->saveEntries(SystemGroup::Guest->value, self::OFF_TOPIC, ['forum.view' => PermissionValue::Deny]);
        $permissions->rebuildAll();
        $admin->post("/threads/{$thread}/announce", ['scope' => 'all'])->assertRedirect();

        $mira = $this->memberClient('Mira');
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertOk()->assertDontSee('Team-only plans');
        $guest = $this->newClient();
        $guest->follow($guest->get('/forums/' . self::GENERAL))->assertOk()->assertDontSee('Team-only plans');
        $admin->follow($admin->get('/forums/' . self::GENERAL))->assertSee('Team-only plans');
    }

    public function testMergingCarriesTheAnnouncementAndPurgingRemovesIt(): void
    {
        $admin = $this->adminClient();
        $kept = $this->startThread($admin, 'Summer event details', 'All about it.');
        $this->pass();
        $merged = $this->startThread($admin, 'Summer event announcement', 'Coming soon.');
        $admin->post("/threads/{$merged}/announce", ['scope' => 'forums', 'forums' => [self::SHOWCASE]])->assertRedirect();

        $confirm = $admin->post('/mod/threads', ['ids' => [$kept, $merged], 'action' => 'merge'])->location();
        $admin->post($confirm, ['target' => (string) $kept])->assertRedirect("/threads/{$kept}/");
        self::assertSame([self::SHOWCASE], static::$db->ints('SELECT node_id FROM thread_announcements WHERE thread_id = ?', [$kept]));
        self::assertNull($this->row('SELECT 1 FROM thread_announcements WHERE thread_id = ?', [$merged]));

        $admin->post("/threads/{$kept}/moderate", ['action' => 'delete', 'hard' => '1'])->assertRedirect();
        self::assertNull($this->row('SELECT 1 FROM thread_announcements WHERE thread_id = ?', [$kept]));
    }

    /** A time this many seconds from now, as the form's date fields hold it (the admin's zone is UTC). */
    private function field(int $offset): string
    {
        return gmdate('Y-m-d\TH:i', $this->clock->timestamp() + $offset);
    }
}
