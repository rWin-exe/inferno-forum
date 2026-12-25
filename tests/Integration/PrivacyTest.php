<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Admin\Maintenance;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\IpRetention;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Time\Duration;
use ZipArchive;

/**
 * Downloading one's data, deleting accounts (by the member after a grace
 * period, or by an administrator) and removing old IP addresses.
 */
final class PrivacyTest extends ForumTestCase
{
    private const string PASSWORD_MIRA = 'Member-pass-4-x';

    public function testMembersDownloadTheirData(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Mira asks', 'My own words, *formatted*.');
        $reply = $this->reply($jonas, $thread, 'An answer from Jonas.');
        $mira->postJson("/posts/{$reply}/react", ['reaction_id' => 1])->assertOk();
        $mira->post("/posts/{$reply}/bookmark")->assertRedirect();
        $idea = $this->startThread($jonas, 'Dark mode', 'Please.', self::SUGGESTIONS);
        $mira->postJson("/threads/{$idea}/vote", ['support' => '1'])->assertOk();

        // Mira signed in a while ago: the download waits until she confirms it is her.
        $this->clock->advance(\Time\Duration::fromMinutes(16));
        $mira->post('/account/privacy/export', [], ['Referer' => 'http://localhost/account/privacy'])->assertRedirect('/confirm?return=%2Faccount%2Fprivacy&resend=1');
        $this->confirmAgain($mira, self::PASSWORD_MIRA);
        $response = $mira->post('/account/privacy/export')->assertOk();
        self::assertSame('application/zip', $response->header('content-type'));
        self::assertStringContainsString('personal-data-Mira-', (string) $response->header('content-disposition'));

        $files = $this->unzip($response->body());
        self::assertSame('mira@example.test', json_decode($files['account.json'], true)['account']['email']);
        $posts = json_decode($files['posts.json'], true);
        self::assertSame(['My own words, *formatted*.'], array_column($posts, 'message'), 'Only the member’s own posts, as written.');
        self::assertSame('Mira asks', json_decode($files['threads.json'], true)[0]['title']);
        self::assertSame((int) $reply, json_decode($files['bookmarks.json'], true)[0]['post_id']);
        self::assertSame((int) $reply, json_decode($files['reactions.json'], true)[0]['post_id']);
        self::assertSame([[$idea, null]], array_map(static fn (array $vote): array => [$vote['thread_id'], $vote['passed_on_from']], json_decode($files['suggestion_votes.json'], true)));
        self::assertNotEmpty(json_decode($files['sign_ins.json'], true));
        self::assertStringContainsString('posts.json', $files['README.txt']);
        self::assertStringNotContainsString('password', strtolower($files['account.json']));

        $mira->post('/account/privacy/export', ['export_password' => self::PASSWORD_MIRA])->assertOk();
        $mira->post('/account/privacy/export', ['export_password' => self::PASSWORD_MIRA])->assertOk();
        $mira->post('/account/privacy/export', ['export_password' => self::PASSWORD_MIRA])->assertStatus(429);
    }

    public function testDeletionWaitsForTheGracePeriodAndCanBeCancelled(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->get('/account/privacy')->assertOk()->assertSee('Delete your account')->assertSee('14 days after you ask');

        $mira->post('/account/privacy/delete', ['delete_password' => self::PASSWORD_MIRA], ['Referer' => 'http://localhost/account/privacy'])
            ->assertRedirect('/account/privacy');
        self::assertSame(0, $this->requestedAt('Mira'), 'The confirmation box is required.');

        $mira->post('/account/privacy/delete', ['delete_password' => self::PASSWORD_MIRA, 'understood' => '1'])->assertRedirect('/account/privacy');
        self::assertGreaterThan(0, $this->requestedAt('Mira'));
        self::assertStringContainsString('will be deleted', $this->mail->last()->subject ?? '');
        $mira->get('/')->assertSee('Your account is scheduled for deletion.');

        $mira->post('/account/privacy/cancel')->assertRedirect('/account/privacy');
        self::assertSame(0, $this->requestedAt('Mira'));

        $mira->post('/account/privacy/delete', ['delete_password' => self::PASSWORD_MIRA, 'understood' => '1']);
        $eraser = $this->app()->container->get(AccountEraser::class);
        $this->clock->advance(Duration::fromSeconds(13 * 86_400));
        self::assertSame(0, $eraser->eraseDue());
        $this->clock->advance(Duration::fromSeconds(2 * 86_400));
        self::assertSame(1, $eraser->eraseDue());
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Mira'"));
    }

    public function testWithoutGracePeriodTheAccountGoesAtOnce(): void
    {
        $this->settings(['account_deletion_days' => 0]);
        $mira = $this->memberClient('Mira');
        $mira->get('/account/privacy')->assertSee('as soon as you confirm');
        $mira->post('/account/privacy/delete', ['delete_password' => self::PASSWORD_MIRA, 'understood' => '1'])->assertRedirect('/');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Mira'"));
        $mira->get('/account')->assertRedirect('/login');
    }

    public function testContentOfDeletedMembersStaysWithoutTheirName(): void
    {
        [$mira, $jonas, $miraId] = $this->scene();
        $thread = (int) $this->scalar("SELECT id FROM threads WHERE title = 'Started by Mira'");
        $jonasScore = (int) $this->scalar("SELECT reaction_score FROM users WHERE username = 'Jonas'");

        $this->erase('Mira');

        self::assertNull($this->row('SELECT id FROM users WHERE id = ?', [$miraId]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE user_id = ?', [$miraId]));
        self::assertSame(3, (int) $this->scalar("SELECT COUNT(*) FROM posts WHERE user_id = 0 AND username = 'Deleted member' AND ip = ''"));
        self::assertSame(['Deleted member', 0], [$this->thread($thread)['username'], (int) $this->thread($thread)['user_id']]);
        self::assertSame($jonasScore - 1, (int) $this->scalar("SELECT reaction_score FROM users WHERE username = 'Jonas'"), 'Her reaction is withdrawn.');
        foreach (['sessions', 'login_log', 'bookmarks', 'thread_watches', 'remember_tokens', 'alerts', 'conversation_participants'] as $table) {
            self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$table} WHERE user_id = ?", [$miraId]), $table);
        }

        $page = $this->newClient()->get("/threads/{$thread}/started-by-mira")->assertOk()->assertSee('Deleted member')->assertSee('Opening words by Mira');
        $page->assertDontSee('/members/' . $miraId);
        $this->newClient()->get("/members/{$miraId}/mira")->assertStatus(404);
        // The conversation stays readable for Jonas, without her name.
        $conversation = (int) $this->scalar('SELECT conversation_id FROM conversation_participants WHERE user_id = ?', [$this->userId('Jonas')]);
        $jonas->get("/conversations/{$conversation}")->assertOk()->assertSee('A private hello')->assertSee('Deleted member');
        $this->assertDerivedDataIsConsistent();
    }

    public function testRemovingContentKeepsWhatOthersRepliedTo(): void
    {
        $this->settings(['deleted_member_content' => 'remove']);
        [, , $miraId] = $this->scene();
        $alone = (int) $this->scalar("SELECT id FROM threads WHERE title = 'Nobody answered'");
        $answered = (int) $this->scalar("SELECT id FROM threads WHERE title = 'Started by Mira'");
        $jonasThread = (int) $this->scalar("SELECT id FROM threads WHERE title = 'Started by Jonas'");

        $this->erase('Mira');

        self::assertNull($this->row('SELECT id FROM threads WHERE id = ?', [$alone]), 'A thread only she wrote in is gone.');
        self::assertSame('Deleted member', $this->thread($answered)['username'], 'The opening post others answered stays, without her name.');
        self::assertSame(['Opening words by Mira', 'Jonas answers Mira'], static::$db->column('SELECT message FROM posts WHERE thread_id = ? ORDER BY position', [$answered]));
        self::assertSame(['Jonas starts', 'Jonas again'], static::$db->column('SELECT message FROM posts WHERE thread_id = ? ORDER BY position', [$jonasThread]));
        self::assertSame(1, (int) $this->thread($jonasThread)['reply_count']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE user_id = ?', [$miraId]));
        $this->assertDerivedDataIsConsistent();
    }

    public function testStaffAreRefusedAndAdministratorsDeleteMembers(): void
    {
        $admin = $this->adminClient();
        $admin->get('/account/privacy')->assertOk()->assertSee('Staff accounts cannot be deleted');
        $admin->post('/account/privacy/delete', ['delete_password' => self::ADMIN_PASSWORD, 'understood' => '1'])->assertStatus(403);

        $this->memberClient('Jonas');
        $jonas = $this->userId('Jonas');
        $admin->get("/admin/members/{$jonas}")->assertOk()->assertSee('Type “Jonas” to confirm');
        $admin->post("/admin/members/{$jonas}/delete", ['confirm_username' => 'jonas'], ['Referer' => "http://localhost/admin/members/{$jonas}"])
            ->assertRedirect("/admin/members/{$jonas}");
        self::assertNotNull($this->row('SELECT id FROM users WHERE id = ?', [$jonas]));
        $admin->post("/admin/members/{$jonas}/delete", ['confirm_username' => 'Jonas'])->assertRedirect('/admin/members');
        self::assertNull($this->row('SELECT id FROM users WHERE id = ?', [$jonas]));
        self::assertSame(['member_delete'], static::$db->column("SELECT action FROM admin_log WHERE action = 'member_delete'"));
        $admin->post('/admin/members/1/delete', ['confirm_username' => 'Admin'], ['Referer' => 'http://localhost/admin/members/1'])->assertRedirect('/admin/members/1');
        self::assertNotNull($this->row('SELECT id FROM users WHERE id = 1'));
    }

    public function testIpAddressesAreRemovedAfterTheRetentionPeriod(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'An old thread');
        self::assertNotSame('', $this->scalar('SELECT ip FROM posts WHERE thread_id = ?', [$thread]));
        $retention = $this->app()->container->get(IpRetention::class);
        $now = $this->clock->timestamp();
        static::$db->insert('registration_requests', ['user_id' => 999, 'note' => '', 'ip' => '198.51.100.4', 'created_at' => $now], idColumn: null);
        static::$db->insert('registration_blocks', ['ip' => '198.51.100.5', 'user_id' => 0, 'reason' => '', 'created_by_user_id' => 1, 'created_at' => $now, 'expires_at' => $now + 400 * 86_400]);

        $this->clock->advance(Duration::fromSeconds(300 * 86_400));
        self::assertSame(0, $retention->prune());
        $this->clock->advance(Duration::fromSeconds(70 * 86_400));
        self::assertGreaterThan(0, $retention->prune());
        self::assertSame('', $this->scalar('SELECT ip FROM posts WHERE thread_id = ?', [$thread]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM login_log WHERE user_id = ?', [$this->userId('Mira')]));
        // Waiting registrations and blocks on registering keep no address longer either.
        self::assertSame('', $this->scalar('SELECT ip FROM registration_requests WHERE user_id = 999'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM registration_blocks'));

        $this->settings(['ip_retention_days' => 0]);
        $this->startThread($this->adminClient(), 'A new thread');
        $this->clock->advance(Duration::fromSeconds(5000 * 86_400));
        self::assertSame(0, $this->app()->container->get(IpRetention::class)->prune());
    }

    /**
     * Mira starts two threads (one answered by Jonas), replies in Jonas's thread,
     * reacts, bookmarks, watches and writes Jonas a private message.
     *
     * @return array{0: TestClient, 1: TestClient, 2: int}
     */
    private function scene(): array
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $answered = $this->startThread($mira, 'Started by Mira', 'Opening words by Mira');
        $this->startThread($mira, 'Nobody answered', 'Only Mira was here');
        $jonasThread = $this->startThread($jonas, 'Started by Jonas', 'Jonas starts');
        $answer = $this->reply($jonas, $answered, 'Jonas answers Mira');
        $miraReply = $this->reply($mira, $jonasThread, 'Mira replies to Jonas');
        $this->reply($jonas, $jonasThread, 'Jonas again');
        $mira->postJson("/posts/{$answer}/react", ['reaction_id' => 1])->assertOk();
        $jonas->postJson("/posts/{$miraReply}/react", ['reaction_id' => 1])->assertOk();
        $mira->post("/posts/{$answer}/bookmark")->assertRedirect();
        $mira->post('/conversations/add', ['recipients' => 'Jonas', 'title' => 'Hello Jonas', 'message' => 'A private hello'])->assertRedirect();
        $this->pass();
        return [$mira, $jonas, $this->userId('Mira')];
    }

    private function erase(string $username): void
    {
        $eraser = $this->app()->container->get(AccountEraser::class);
        $user = $this->app()->container->get(\Inferno\User\UserRepository::class)->find($this->userId($username));
        self::assertNotNull($user);
        $eraser->erase($user);
    }

    /**
     * @return array<string, string> file name => contents
     */
    private function unzip(string $archive): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'inferno-test-');
        file_put_contents($path, $archive);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $files[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);
        return $files;
    }

    private function assertDerivedDataIsConsistent(): void
    {
        $snapshot = static fn (): array => [
            'threads' => static::$db->select('SELECT id, reply_count, first_post_id, last_post_id, last_post_user_id FROM threads ORDER BY id'),
            'nodes' => static::$db->select('SELECT id, thread_count, post_count, last_post_id FROM nodes ORDER BY id'),
            'users' => static::$db->select('SELECT id, message_count, thread_count, solution_count, reaction_score FROM users ORDER BY id'),
            'search' => static::$db->select("SELECT content_id, thread_id, node_id, user_id FROM search_index WHERE content_type = 'post' ORDER BY content_id"),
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

    private function requestedAt(string $username): int
    {
        return (int) $this->scalar('SELECT deletion_requested_at FROM users WHERE username = ?', [$username]);
    }

    /**
     * @param array<string, string|int|bool> $values
     */
    private function settings(array $values): void
    {
        $this->app()->container->get(Settings::class)->save($values);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
