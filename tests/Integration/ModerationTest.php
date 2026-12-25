<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

final class ModerationTest extends ForumTestCase
{
    public function testSoftDeleteAndRestoreKeepCountersAndPositionsConsistent(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $a = $this->reply($mira, $thread, 'A');
        $b = $this->reply($mira, $thread, 'B');
        $admin = $this->adminClient();

        $admin->post("/posts/{$a}/delete", ['reason' => 'off topic'])->assertRedirect();
        self::assertSame(1, (int) $this->thread($thread)['reply_count']);
        self::assertSame(2, (int) $this->node(self::GENERAL)['post_count']);
        self::assertSame(['visible' => 0, 'deleted' => 1], [
            'visible' => (int) $this->scalar('SELECT position FROM posts WHERE thread_id = ? AND position = 0 AND state = ?', [$thread, 'visible']),
            'deleted' => (int) $this->scalar('SELECT position FROM posts WHERE id = ?', [$a]),
        ]);
        self::assertSame(1, (int) $this->scalar('SELECT position FROM posts WHERE id = ?', [$b]));
        self::assertSame(2, (int) $this->scalar("SELECT message_count FROM users WHERE username = 'Mira'"));

        // Deleted content: hidden from guests, visible to moderators with the reason.
        $this->newClient()->get("/posts/{$a}")->assertStatus(404);
        $admin->follow($admin->get("/posts/{$a}"))->assertOk()->assertSee('off topic');

        $admin->post("/posts/{$a}/restore")->assertRedirect();
        self::assertSame(2, (int) $this->thread($thread)['reply_count']);
        self::assertSame([0, 1, 2], array_map(intval(...), static::$db->column('SELECT position FROM posts WHERE thread_id = ? ORDER BY id', [$thread])));
        self::assertSame(3, (int) $this->scalar("SELECT message_count FROM users WHERE username = 'Mira'"));
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action IN ('post_delete', 'post_restore')"));
    }

    public function testDeletingTheFirstPostDeletesTheThread(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $this->reply($mira, $thread, 'reply');
        $first = (int) $this->thread($thread)['first_post_id'];
        $this->adminClient()->post("/posts/{$first}/delete")->assertRedirect();
        self::assertSame('deleted', $this->thread($thread)['state']);
        self::assertSame(0, (int) $this->node(self::GENERAL)['thread_count']);
        self::assertSame(0, (int) $this->scalar("SELECT message_count FROM users WHERE username = 'Mira'"));
        $this->newClient()->get("/threads/{$thread}")->assertStatus(404);
    }

    public function testHardDeleteRemovesEverything(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira);
        $post = $this->reply($mira, $thread, 'to be purged');
        $jonas->postJson("/posts/{$post}/react", ['reaction_id' => 1])->assertOk();
        $this->adminClient()->post("/posts/{$post}/delete", ['hard' => '1'])->assertRedirect();
        self::assertNull($this->row('SELECT id FROM posts WHERE id = ?', [$post]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM post_reactions WHERE post_id = ?', [$post]));
        self::assertSame(0, (int) $this->scalar("SELECT reaction_score FROM users WHERE username = 'Mira'"));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM search_index WHERE content_id = ?", [$post]));
    }

    public function testModeratedForumsQueueContentForApproval(): void
    {
        static::$db->update('nodes', ['moderate_replies' => 1], ['id' => self::GENERAL]);
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $data = $mira->postJson("/threads/{$thread}/reply", ['message' => 'Needs approval'])->assertOk()->json();
        self::assertTrue($data['moderated']);
        $post = (int) $data['post_id'];
        self::assertSame(0, (int) $this->thread($thread)['reply_count']);

        $this->newClient()->follow($this->newClient()->get("/threads/{$thread}"))->assertDontSee('Needs approval');
        $admin = $this->adminClient();
        $admin->get('/mod/approvals')->assertOk()->assertSee('Needs approval');
        $admin->post("/posts/{$post}/approve")->assertRedirect();
        self::assertSame(1, (int) $this->thread($thread)['reply_count']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'approved'"));
    }

    public function testLockingStopsRepliesFromMembers(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $this->adminClient()->post("/threads/{$thread}/moderate", ['action' => 'lock'])->assertRedirect();
        $mira->postJson("/threads/{$thread}/reply", ['message' => 'Can I?'])->assertStatus(403);
        $this->reply($this->adminClient(), $thread, 'Staff may still reply');
    }

    public function testMovingThreadsUpdatesBothForums(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $this->adminClient()->post("/threads/{$thread}/moderate", ['action' => 'move', 'node_id' => 6])->assertRedirect();
        self::assertSame(6, (int) $this->thread($thread)['node_id']);
        self::assertSame(0, (int) $this->node(self::GENERAL)['thread_count']);
        self::assertSame(1, (int) $this->node(6)['thread_count']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'thread_moved'"));
    }

    public function testMembersCannotUseModerationTools(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $this->memberClient('Jonas')->post("/threads/{$thread}/moderate", ['action' => 'lock'])->assertStatus(403);
        $mira->get('/mod')->assertStatus(403);
        $mira->get('/admin')->assertStatus(403);
    }

    public function testReportsReachModeratorsAndCanBeResolved(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira);
        $post = (int) $this->thread($thread)['first_post_id'];
        $jonas->post("/posts/{$post}/report", ['reason' => 'This is spam, please remove'])->assertRedirect();
        $report = (int) $this->scalar("SELECT id FROM reports WHERE content_id = ?", [$post]);
        $admin = $this->adminClient();
        $admin->get("/mod/reports/{$report}")->assertOk()->assertSee('This is spam');
        $admin->post("/mod/reports/{$report}", ['state' => 'resolved', 'comment' => 'Handled'])->assertRedirect('/mod');
        self::assertSame('resolved', $this->scalar('SELECT state FROM reports WHERE id = ?', [$report]));
        // Members cannot report their own content.
        $mira->post("/posts/{$post}/report", ['reason' => 'self report'])->assertStatus(403);
    }
}
