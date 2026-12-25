<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

/**
 * Reading and writing in a thread that others use at the same time: quick
 * replies bring along what others wrote meanwhile, mentions added by editing
 * alert, reading a thread page marks the alerts of its posts as seen, and
 * authors delete their thread only while nobody has replied.
 */
final class ThreadFixesTest extends ForumTestCase
{
    public function testAQuickReplyBringsAlongWhatOthersWroteMeanwhile(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'A quiet afternoon');
        $first = (int) $this->thread($thread)['first_post_id'];
        // Jonas answers while Mira still has the page open.
        $answer = $this->reply($jonas, $thread, 'An answer Mira has not seen');

        $data = $mira->postJson("/threads/{$thread}/reply", ['message' => 'My follow-up', 'after' => (string) $first, 'last_page' => '1'])->assertOk()->json();
        self::assertStringContainsString('An answer Mira has not seen', (string) $data['html']);
        self::assertStringContainsString('My follow-up', (string) $data['html']);
        self::assertSame($data['post_id'], $data['last_id']);
        self::assertArrayNotHasKey('redirect', $data);
        self::assertGreaterThan(0, $answer);
    }

    public function testReplyingFromAnEarlierPageLeavesWhatOthersWroteUnread(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Many pages long');
        $first = (int) $this->thread($thread)['first_post_id'];
        $this->reply($jonas, $thread, 'Something Mira has not read yet');

        $data = $mira->postJson("/threads/{$thread}/reply", ['message' => 'Replying from page one', 'after' => (string) $first, 'last_page' => '0'])->assertOk()->json();
        self::assertStringContainsString('/posts/' . $data['post_id'], (string) $data['redirect'], 'The reply is shown where it is.');
        $readAt = (int) $this->scalar('SELECT read_at FROM thread_reads WHERE thread_id = ? AND user_id = ?', [$thread, $this->userId('Mira')]);
        $jonasAt = (int) $this->scalar("SELECT created_at FROM posts WHERE thread_id = ? AND user_id = ?", [$thread, $this->userId('Jonas')]);
        self::assertLessThan($jonasAt, $readAt, "Jonas's reply stays unread for Mira.");
    }

    public function testAMentionAddedByEditingAlertsOnce(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Planning the meetup');
        $post = (int) $this->thread($thread)['first_post_id'];

        $mira->post("/posts/{$post}/edit", ['message' => 'What do you think, @Jonas?'])->assertRedirect();
        $this->pass();
        $mira->post("/posts/{$post}/edit", ['message' => 'What do you think, @Jonas? Updated.'])->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'mention' AND content_id = ?", [$this->userId('Jonas'), $post]));
    }

    public function testReadingAThreadPageMarksItsPostAlertsSeen(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Hello @Jonas', 'Hi @Jonas, welcome!');
        $jonasId = $this->userId('Jonas');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'mention' AND viewed_at = 0", [$jonasId]));
        $jonas->follow($jonas->get("/threads/{$thread}"))->assertOk();
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'mention' AND viewed_at = 0", [$jonasId]));
        self::assertSame(0, (int) $this->scalar('SELECT alerts_unread FROM users WHERE id = ?', [$jonasId]));
    }

    public function testAuthorsDeleteTheirThreadOnlyWhileNobodyReplied(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lonely = $this->startThread($mira, 'Nobody answered yet');
        $mira->post('/posts/' . (int) $this->thread($lonely)['first_post_id'] . '/delete')->assertRedirect();
        self::assertSame('deleted', $this->thread($lonely)['state']);

        $this->pass();
        $answered = $this->startThread($mira, 'Jonas answered this one');
        $this->reply($jonas, $answered, 'An answer');
        $mira->post('/posts/' . (int) $this->thread($answered)['first_post_id'] . '/delete')->assertStatus(403);
        self::assertSame('visible', $this->thread($answered)['state']);
    }

    public function testApprovedRepliesAreAnnouncedLikeNewOnes(): void
    {
        static::$db->update('nodes', ['moderate_replies' => 1], ['id' => self::GENERAL]);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->memberClient('Lea');
        $thread = $this->startThread($jonas, 'Ideas for the garden');
        // Jonas watches his thread (members watch the threads they start).
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM thread_watches WHERE thread_id = ? AND user_id = ?', [$thread, $this->userId('Jonas')]));
        $data = $mira->postJson("/threads/{$thread}/reply", ['message' => 'Plant tulips, right @Lea?'])->assertOk()->json();
        self::assertTrue($data['moderated']);
        // Nobody hears of it while it waits.
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type IN ('mention', 'reply')"));

        $this->adminClient()->post('/posts/' . (int) $data['post_id'] . '/approve')->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'mention' AND user_id = ?", [$this->userId('Lea')]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'reply' AND user_id = ?", [$this->userId('Jonas')]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'approved' AND user_id = ?", [$this->userId('Mira')]));
    }

    public function testTheForumTreeStaysSound(): void
    {
        $admin = $this->adminClient();
        $link = static::$db->insert('nodes', [
            'title' => 'Our blog', 'slug' => 'our-blog', 'description' => '', 'node_type' => 'link', 'parent_id' => 0, 'display_order' => 99,
            'icon' => '', 'link_url' => 'https://blog.example', 'created_at' => $this->clock->timestamp(),
        ]);
        $form = fn (string $type, int $parent): array => [
            'title' => 'General Discussion', 'description' => '', 'node_type' => $type, 'parent_id' => (string) $parent,
            'display_order' => '1', 'icon' => '', 'link_url' => $type === 'link' ? 'https://example.test' : '', 'count_messages' => '1',
            'default_sort' => 'last_post', 'forum_mode' => 'discussions', 'allow_posting' => '1',
        ];
        $this->startThread($this->memberClient('Mira'));
        $parent = (int) $this->node(self::GENERAL)['parent_id'];

        // Nothing lives inside a link…
        $admin->post('/admin/nodes/' . self::GENERAL . '/edit', $form('forum', $link), ['Referer' => 'http://localhost/admin/nodes/' . self::GENERAL . '/edit'])->assertRedirect('/admin/nodes/' . self::GENERAL . '/edit');
        self::assertSame($parent, (int) $this->node(self::GENERAL)['parent_id']);
        // …and a forum with threads stays a forum.
        $admin->post('/admin/nodes/' . self::GENERAL . '/edit', $form('category', $parent), ['Referer' => 'http://localhost/admin/nodes/' . self::GENERAL . '/edit'])->assertRedirect('/admin/nodes/' . self::GENERAL . '/edit');
        $admin->get('/admin/nodes/' . self::GENERAL . '/edit')->assertSee('This forum has threads, so it stays a forum.');
        self::assertSame('forum', $this->node(self::GENERAL)['node_type']);
    }

    public function testDraftsHaveLimits(): void
    {
        $mira = $this->memberClient('Mira');
        $this->app()->container->get(\Inferno\Settings\Settings::class)->save(['max_message_length' => 1000]);
        $mira->postJson('/api/drafts', ['key' => 'thread:1', 'message' => str_repeat('a', 5000)])->assertOk();
        self::assertSame(1000, mb_strlen((string) $this->scalar("SELECT message FROM drafts WHERE draft_key = 'thread:1'")));

        // At most 50 per member: the one touched longest ago goes.
        foreach (range(1, 52) as $n) {
            $mira->postJson('/api/drafts', ['key' => "node:{$n}", 'message' => "Draft {$n}"])->assertOk();
            $this->clock->advance(\Time\Duration::fromSeconds(1));
        }
        self::assertSame(50, (int) $this->scalar('SELECT COUNT(*) FROM drafts WHERE user_id = ?', [$this->userId('Mira')]));
        self::assertNull($this->row("SELECT draft_key FROM drafts WHERE draft_key = 'thread:1'"));
        self::assertNull($this->row("SELECT draft_key FROM drafts WHERE draft_key = 'node:1'"));
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
