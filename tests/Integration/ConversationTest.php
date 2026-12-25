<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;

final class ConversationTest extends ForumTestCase
{
    public function testStartingAConversationMarksItUnreadForRecipientsOnly(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');

        $id = $this->start($mira, 'Jonas, Lena', 'Weekend plans', 'Shall we meet **Saturday**?');
        self::assertSame(['Jonas' => 1, 'Lena' => 1, 'Mira' => 0], $this->unreadCounts());
        self::assertSame(0, $this->badge($mira));
        self::assertSame(1, $this->badge($jonas));

        $jonas->get('/')->assertOk()->assertSee('data-conversations-count aria-hidden="true">1<')->assertSee('aria-label="Conversations (1 unread)"');
        $jonas->get('/conversations')->assertOk()->assertSee('Weekend plans')->assertSee('is-unread');
        $jonas->get('/conversations?filter=unread')->assertOk()->assertSee('Weekend plans');

        $page = $jonas->get("/conversations/{$id}")->assertOk();
        $page->assertSee('<strong>Saturday</strong>')->assertSee('noindex, nofollow');
        self::assertSame(0, $this->badge($jonas));
        self::assertSame(1, $this->badge($lena));
        $jonas->get('/conversations?filter=unread')->assertOk()->assertDontSee('Weekend plans');
    }

    public function testRepliesMarkOtherParticipantsUnreadAndRenderSafely(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $id = $this->start($mira, 'Jonas', 'Hello there', 'First message');
        $jonas->get("/conversations/{$id}")->assertOk();

        $data = $jonas->postJson("/conversations/{$id}/reply", ['message' => "<script>alert(1)</script> **bold** reply", 'last_page' => '1'])->assertOk()->json();
        $this->pass();
        self::assertStringContainsString('<strong>bold</strong>', (string) $data['html']);
        self::assertStringNotContainsString('<script>alert', (string) $data['html']);
        self::assertStringContainsString('&lt;script&gt;', (string) $data['html']);

        $conversation = $this->row('SELECT * FROM conversations WHERE id = ?', [$id]) ?? [];
        self::assertSame(1, (int) $conversation['reply_count']);
        self::assertSame((int) $data['post_id'], (int) $conversation['last_message_id']);
        self::assertSame('Jonas', $conversation['last_message_username']);
        self::assertSame(1, $this->badge($mira));
        self::assertSame(0, $this->badge($jonas));

        // Unread link jumps to the first message Mira has not seen yet.
        $mira->get("/conversations/{$id}/unread")->assertRedirect("/conversations/messages/{$data['post_id']}");
        $mira->get("/conversations/messages/{$data['post_id']}")->assertRedirect("/conversations/{$id}#message-{$data['post_id']}");

        $quote = $mira->get("/conversations/messages/{$data['post_id']}/quote", ['Accept' => 'application/json'])->assertOk()->json();
        self::assertStringStartsWith('[quote="Jonas"]', (string) $quote['markdown']);
    }

    public function testConversationsAreInvisibleToEveryoneElseIncludingStaff(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        $outsider = $this->memberClient('Lena');
        $id = $this->start($mira, 'Jonas', 'Private matters', 'Just between us');
        $message = (int) $this->scalar('SELECT first_message_id FROM conversations WHERE id = ?', [$id]);

        foreach ([$outsider, $this->adminClient()] as $client) {
            $client->get("/conversations/{$id}")->assertStatus(404);
            $client->get("/conversations/messages/{$message}")->assertStatus(404);
            $client->get("/conversations/messages/{$message}/quote")->assertStatus(404);
            $client->post("/conversations/{$id}/reply", ['message' => 'Let me in'])->assertStatus(404);
            $client->post("/conversations/{$id}/invite", ['recipients' => 'Lena'])->assertStatus(404);
            $client->get('/conversations')->assertOk()->assertDontSee('Private matters');
        }
        $this->newClient()->get("/conversations/{$id}")->assertRedirect('/login');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM conversation_messages WHERE conversation_id = ?', [$id]));
    }

    public function testRecipientsAreValidated(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        static::$db->execute("UPDATE users SET allow_conversations = ? WHERE username = 'Jonas'", [false]);

        $this->assertRejected($mira, 'Jonas', 'does not accept private conversations');
        $this->assertRejected($mira, 'Nobody Here', 'There is no active member called');
        $this->assertRejected($mira, 'Mira', 'You cannot start a conversation with yourself');
        $this->assertRejected($mira, implode(', ', array_map(static fn (int $i): string => "Member{$i}", range(1, 12))), 'at most 10 other participants');
        $mira->post('/conversations/add', ['recipients' => 'Jonas', 'title' => '', 'message' => 'Hi'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM conversations'));

        // Staff may still contact members who opted out.
        $this->start($this->adminClient(), 'Jonas', 'Account notice', 'Please read this.');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM conversations'));
    }

    public function testLeavingRemovesTheConversationUntilSomeoneReplies(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');
        $id = $this->start($mira, 'Jonas, Lena', 'Group chat', 'Hi both');

        $jonas->post("/conversations/{$id}/leave", ['mode' => 'accept'])->assertRedirect('/conversations');
        $lena->post("/conversations/{$id}/leave", ['mode' => 'ignore'])->assertRedirect('/conversations');
        $jonas->get('/conversations')->assertOk()->assertDontSee('Group chat');
        $jonas->get("/conversations/{$id}")->assertStatus(404);
        self::assertSame(0, $this->badge($jonas));

        $mira->postJson("/conversations/{$id}/reply", ['message' => 'Anyone?'])->assertOk();
        $this->pass();
        $jonas->get('/conversations')->assertOk()->assertSee('Group chat');
        self::assertSame(1, $this->badge($jonas));
        $lena->get("/conversations/{$id}")->assertStatus(404);
        self::assertSame(0, $this->badge($lena));

        // The starter cannot pull back someone who chose to ignore the conversation.
        $mira->post("/conversations/{$id}/invite", ['recipients' => 'Lena'])->assertRedirect();
        self::assertSame('left_permanently', $this->scalar("SELECT p.state FROM conversation_participants p JOIN users u ON u.id = p.user_id WHERE u.username = 'Lena'"));

        // When the last active participant leaves, everything is deleted.
        $jonas->post("/conversations/{$id}/leave", ['mode' => 'ignore'])->assertRedirect();
        $mira->post("/conversations/{$id}/leave", ['mode' => 'accept'])->assertRedirect();
        self::assertNull($this->row('SELECT id FROM conversations WHERE id = ?', [$id]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM conversation_messages WHERE conversation_id = ?', [$id]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ?', [$id]));
    }

    public function testOnlyTheStarterCanInviteAndClose(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');
        $id = $this->start($mira, 'Jonas', 'Planning', 'Draft agenda');

        $jonas->post("/conversations/{$id}/invite", ['recipients' => 'Lena'])->assertStatus(403);
        $mira->post("/conversations/{$id}/invite", ['recipients' => 'Lena, Jonas'])->assertRedirect("/conversations/{$id}");
        self::assertSame(1, $this->badge($lena));
        $lena->get("/conversations/{$id}")->assertOk()->assertSee('Draft agenda');

        $jonas->post("/conversations/{$id}/status", ['status' => 'closed'])->assertStatus(403);
        $mira->post("/conversations/{$id}/status", ['status' => 'closed'])->assertRedirect();
        $jonas->postJson("/conversations/{$id}/reply", ['message' => 'Can I still reply?'])->assertStatus(403);
        $jonas->get("/conversations/{$id}")->assertOk()->assertSee('This conversation is closed');
        $mira->postJson("/conversations/{$id}/reply", ['message' => 'Starter can'])->assertOk();
    }

    public function testStarsBelongToTheMemberWhoSetsThem(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');
        $kept = $this->start($mira, 'Jonas', 'Keep this one', 'Important');
        $this->start($mira, 'Jonas', 'Small talk', 'Weather');

        $mira->get('/conversations?filter=starred')->assertOk()->assertSee('No starred conversations')->assertDontSee('Keep this one');
        self::assertSame(['starred' => true, 'message' => 'Conversation starred.'], $mira->postJson("/conversations/{$kept}/star", ['starred' => '1'])->assertOk()->json());
        $starred = $mira->get('/conversations?filter=starred')->assertOk()->body();
        self::assertStringContainsString('Keep this one', $starred);
        self::assertStringNotContainsString('Small talk', $starred);
        self::assertStringContainsString('aria-pressed="true"', $mira->get("/conversations/{$kept}")->assertOk()->body());
        // Nobody else sees the star.
        $jonas->get('/conversations?filter=starred')->assertOk()->assertDontSee('Keep this one');
        $lena->post("/conversations/{$kept}/star", ['starred' => '1'])->assertStatus(404);

        // Without script the form returns to the list it came from, never elsewhere.
        $mira->post("/conversations/{$kept}/star", ['starred' => '0', 'return' => '/conversations?filter=starred'])->assertRedirect('/conversations?filter=starred');
        $mira->get('/conversations?filter=starred')->assertOk()->assertDontSee('Keep this one');
        $mira->post("/conversations/{$kept}/star", ['starred' => '1', 'return' => 'https://elsewhere.example/'])->assertRedirect("/conversations/{$kept}");
        // Leaving hides the conversation; the star is still there when a reply brings it back.
        $mira->post("/conversations/{$kept}/leave", ['mode' => 'keep'])->assertRedirect();
        $mira->get('/conversations?filter=starred')->assertOk()->assertDontSee('Keep this one');
        $jonas->postJson("/conversations/{$kept}/reply", ['message' => 'Are you still there?'])->assertOk();
        $mira->get('/conversations?filter=starred')->assertOk()->assertSee('Keep this one');
    }

    public function testMarkUnreadAndPermalinksAcrossPages(): void
    {
        $this->app()->container->get(Settings::class)->save(['posts_per_page' => 5]);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $id = $this->start($mira, 'Jonas', 'Long chat', 'Message zero');
        $ids = [];
        foreach (range(1, 6) as $i) {
            $ids[] = (int) $jonas->postJson("/conversations/{$id}/reply", ['message' => "Message {$i}"])->assertOk()->json()['post_id'];
            $this->pass();
        }
        // Six replies + the opening message = 7 messages: positions 5 and 6 are on page 2.
        $mira->get("/conversations/messages/{$ids[4]}")->assertRedirect("/conversations/{$id}?page=2#message-{$ids[4]}");
        $mira->get("/conversations/messages/{$ids[0]}")->assertRedirect("/conversations/{$id}#message-{$ids[0]}");

        // Reading only the first page keeps the conversation unread.
        $mira->get("/conversations/{$id}")->assertOk();
        self::assertSame(1, $this->badge($mira));
        $mira->get("/conversations/{$id}?page=2")->assertOk()->assertSee('Message 6');
        self::assertSame(0, $this->badge($mira));

        $mira->post("/conversations/{$id}/mark-unread")->assertRedirect('/conversations');
        self::assertSame(1, $this->badge($mira));
    }

    public function testReportedMessagesAreVisibleToStaffWithoutTheConversation(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $id = $this->start($mira, 'Jonas', 'Suspicious offer', 'Buy cheap stuff at spam.example');
        $message = (int) $this->scalar('SELECT first_message_id FROM conversations WHERE id = ?', [$id]);

        $mira->get("/conversations/messages/{$message}/report")->assertStatus(403);
        $jonas->get("/conversations/messages/{$message}/report")->assertOk()->assertSee('Staff will only see this message');
        $jonas->post("/conversations/messages/{$message}/report", ['reason' => 'This is spam'])->assertRedirect("/conversations/messages/{$message}");

        $report = $this->row("SELECT * FROM reports WHERE content_type = 'conversation_message' AND content_id = ?", [$message]) ?? [];
        self::assertSame('Mira', $report['content_username']);
        $admin = $this->adminClient();
        $admin->get('/mod/reports/' . $report['id'])->assertOk()->assertSee('spam.example')->assertSee('Private conversation message');
        $admin->get("/conversations/{$id}")->assertStatus(404);
    }

    public function testStartingIsRateLimitedAndPermissionChecked(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        foreach (range(1, 10) as $i) {
            $this->start($mira, 'Jonas', "Conversation {$i}", 'Hello');
        }
        $mira->post('/conversations/add', ['recipients' => 'Jonas', 'title' => 'One too many', 'message' => 'Hello'])->assertStatus(429);

        static::$db->execute("DELETE FROM permission_entries WHERE permission = 'conversation.start'");
        $this->app()->container->get(\Inferno\Permission\PermissionService::class)->rebuildAll();
        $this->memberClient('Lena')->get('/conversations/add')->assertStatus(403);
    }

    private function start(TestClient $client, string $recipients, string $title, string $message): int
    {
        $response = $client->post('/conversations/add', ['recipients' => $recipients, 'title' => $title, 'message' => $message]);
        $response->assertRedirect('/conversations/');
        $this->pass();
        preg_match('~/conversations/(\d+)~', $response->location(), $m);
        return (int) $m[1];
    }

    private function assertRejected(TestClient $client, string $recipients, string $error): void
    {
        $client->post('/conversations/add', ['recipients' => $recipients, 'title' => 'Valid title', 'message' => 'Hello'])->assertRedirect();
        $client->get('/conversations/add')->assertOk()->assertSee(htmlspecialchars($error, ENT_QUOTES | ENT_HTML5));
    }

    private function badge(TestClient $client): int
    {
        return (int) $client->get('/api/badges', ['Accept' => 'application/json'])->assertOk()->json()['conversations'];
    }

    /**
     * @return array<string, int>
     */
    private function unreadCounts(): array
    {
        $counts = [];
        foreach (static::$db->select(
            "SELECT u.username, (SELECT COUNT(*) FROM conversation_participants p WHERE p.user_id = u.id AND p.is_unread = 1 AND p.state = 'active') AS unread
             FROM users u WHERE u.username IN ('Mira', 'Jonas', 'Lena') ORDER BY u.username",
        ) as $row) {
            $counts[(string) $row['username']] = (int) $row['unread'];
        }
        ksort($counts);
        return $counts;
    }
}
