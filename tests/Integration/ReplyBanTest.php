<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Moderation\ReplyBans;
use Inferno\Permission\PermissionService;
use Inferno\Privacy\AccountEraser;
use Inferno\Support\Str;
use Inferno\User\SystemGroup;
use Time\Duration;

final class ReplyBanTest extends ForumTestCase
{
    public function testAModeratorStopsAMemberFromReplyingAndTheMemberSeesWhy(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Heated debate');
        $other = $this->startThread($mira, 'Quiet corner');
        $admin = $this->adminClient();

        $admin->get("/threads/{$thread}/reply-bans?member=Jonas")->assertOk()->assertSee('value="Jonas"', false)->assertSee('No member is kept from replying');
        $admin->post("/threads/{$thread}/reply-bans", ['username' => '@Jonas', 'days' => '3', 'reason' => 'Stay on topic, please'])
            ->assertRedirect("/threads/{$thread}/reply-bans");

        $ban = $this->row('SELECT * FROM thread_reply_bans WHERE thread_id = ?', [$thread]);
        self::assertNotNull($ban);
        self::assertSame([$this->userId('Jonas'), 1, 3 * 86_400], [(int) $ban['user_id'], (int) $ban['banned_by_user_id'], (int) $ban['expires_at'] - $this->clock->timestamp()]);
        $admin->get("/threads/{$thread}/reply-bans")->assertOk()->assertSee('Jonas')->assertSee('Stay on topic, please')->assertDontSee('No member is kept from replying');

        $page = $jonas->get($this->threadPath($thread))->assertOk()->assertSee('stopped you from replying to this thread until')->assertSee('Reason: Stay on topic, please');
        self::assertStringNotContainsString('data-quick-reply', $page->body());
        self::assertStringNotContainsString('data-quote=', $page->body(), 'Quoting leads to a reply, so it goes as well.');
        $jonas->post("/threads/{$thread}/reply", ['message' => 'But I have more to say!'])->assertStatus(403)->assertSee('A moderator has stopped you from replying to this thread.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE thread_id = ? AND user_id = ?', [$thread, $this->userId('Jonas')]));

        // Only this thread, and only this member.
        $this->reply($jonas, $other, 'Elsewhere I can still talk.');
        $this->reply($mira, $thread, 'Mira replies as before.');

        $jonas->get('/alerts')->assertSee('stopped you from replying to “Heated debate”');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'reply_ban'"));
        $log = $this->row("SELECT * FROM moderation_log WHERE action = 'thread_reply_ban'");
        self::assertNotNull($log);
        self::assertSame([$thread, $this->userId('Jonas')], [(int) $log['content_id'], (int) $log['content_user_id']]);
        $admin->get('/mod/log')->assertSee('Stopped a member from replying')->assertSee('Member: Jonas')->assertSee('Days: 3')->assertSee('Reason: Stay on topic, please');

        // The ban ends by itself, and its row is cleared away later.
        $this->clock->advance(Duration::fromSeconds(3 * 86_400 + 1));
        $jonas = $this->newClient();
        $jonas->login('Jonas', 'Member-pass-5-x')->assertRedirect('/');
        $jonas->get($this->threadPath($thread))->assertSee('data-quick-reply', false)->assertDontSee('stopped you from replying');
        $this->reply($jonas, $thread, 'Back in the conversation.');
        self::assertSame(1, $this->app()->container->get(ReplyBans::class)->purgeExpired());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_reply_bans'));
    }

    public function testBansCanBeChangedAndLifted(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Long discussion');
        $admin = $this->adminClient();

        $admin->post("/threads/{$thread}/reply-bans", ['username' => 'Jonas', 'days' => '0', 'reason' => '']);
        self::assertSame(0, (int) $this->scalar('SELECT expires_at FROM thread_reply_bans WHERE thread_id = ?', [$thread]));
        $jonas->get($this->threadPath($thread))->assertSee('until further notice')->assertDontSee('Reason:');
        $admin->get("/threads/{$thread}/reply-bans")->assertSee('Until lifted');
        $admin->get($this->threadPath($thread))->assertSee('Reply bans <span class="count-pill">1</span>', false);

        // Banning again changes the ban rather than adding one.
        $admin->post("/threads/{$thread}/reply-bans", ['username' => 'jonas', 'days' => '1', 'reason' => 'Shorter after all']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM thread_reply_bans'));
        self::assertSame(86_400, (int) $this->scalar('SELECT expires_at FROM thread_reply_bans') - $this->clock->timestamp());

        $jonasId = $this->userId('Jonas');
        $admin->post("/threads/{$thread}/reply-bans/{$jonasId}/lift")->assertRedirect("/threads/{$thread}/reply-bans");
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_reply_bans'));
        self::assertSame(['thread_reply_ban', 'thread_reply_ban', 'thread_reply_unban'], static::$db->column("SELECT action FROM moderation_log WHERE action LIKE 'thread_reply%' ORDER BY id"));
        $this->reply($jonas, $thread, 'Thank you for letting me back in.');

        // Lifting twice changes nothing and logs nothing.
        $admin->post("/threads/{$thread}/reply-bans/{$jonasId}/lift")->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'thread_reply_unban'"));
        $admin->get("/threads/{$thread}/reply-bans")->assertSee('This member was no longer kept from replying.');
    }

    public function testOnlyModeratorsBanAndNeverStaffModeratorsOrThemselves(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        $this->createMember('Moritz', 'Member-password-1', SystemGroup::Moderator->value);
        $thread = $this->startThread($mira, 'Open to all');
        $jonasId = $this->userId('Jonas');

        $mira->get("/threads/{$thread}/reply-bans")->assertStatus(403);
        $mira->post("/threads/{$thread}/reply-bans", ['username' => 'Jonas', 'days' => '1'])->assertStatus(403);
        $mira->post("/threads/{$thread}/reply-bans/{$jonasId}/lift")->assertStatus(403);
        $this->newClient()->get("/threads/{$thread}/reply-bans")->assertRedirect('/login');
        $this->newClient()->get($this->threadPath($thread))->assertDontSee('reply-bans');
        $mira->get($this->threadPath($thread))->assertDontSee('reply-bans');

        $admin = $this->adminClient();
        $form = "/threads/{$thread}/reply-bans";
        $admin->post($form, ['username' => 'Admin', 'days' => '1'], ['Referer' => "http://localhost{$form}"])->assertRedirect($form);
        $admin->get($form)->assertSee('You cannot stop yourself, staff or moderators of this forum from replying.');
        $admin->post($form, ['username' => 'Moritz', 'days' => '1'], ['Referer' => "http://localhost{$form}"]);
        $admin->get($form)->assertSee('You cannot stop yourself, staff or moderators of this forum from replying.');
        $admin->post($form, ['username' => 'Nobody here', 'days' => '1'], ['Referer' => "http://localhost{$form}"]);
        $admin->get($form)->assertSee('There is no member with this name.');
        $admin->post($form, ['username' => 'Jonas', 'days' => '5'], ['Referer' => "http://localhost{$form}"]);
        $admin->get($form)->assertSee('Choose how long the ban lasts.');
        $admin->post($form, ['username' => 'Jonas', 'days' => '1', 'reason' => str_repeat('x', 201)], ['Referer' => "http://localhost{$form}"]);
        $admin->get($form)->assertSee('Keep the reason to 200 characters or fewer.');

        // A member of no staff group who moderates this forum is not kept out either.
        $helpers = static::$db->insert('user_groups', ['title' => 'Helpers', 'user_title' => 'Helper', 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        static::$db->insert('permission_entries', ['group_id' => $helpers, 'node_id' => self::GENERAL, 'permission' => 'forum_mod.lock', 'value' => 1], idColumn: null);
        $combination = $this->app()->container->get(PermissionService::class)->combinationIdFor([SystemGroup::Registered->value, $helpers]);
        static::$db->insert('user_group_members', ['user_id' => $jonasId, 'group_id' => $helpers], idColumn: null);
        static::$db->update('users', ['permission_combination_id' => $combination], ['id' => $jonasId]);
        $admin->post($form, ['username' => 'Jonas', 'days' => '1'], ['Referer' => "http://localhost{$form}"]);
        $admin->get($form)->assertSee('You cannot stop yourself, staff or moderators of this forum from replying.');

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_reply_bans'));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'thread_reply_ban'"));
    }

    public function testAMemberWhoComesToModerateIsNoLongerKeptOut(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Before the promotion');
        $this->adminClient()->post("/threads/{$thread}/reply-bans", ['username' => 'Jonas', 'days' => '0']);

        static::$db->update('users', [
            'primary_group_id' => SystemGroup::Moderator->value,
            'permission_combination_id' => $this->app()->container->get(PermissionService::class)->combinationIdFor([SystemGroup::Moderator->value]),
        ], ['id' => $this->userId('Jonas')]);
        $jonas = $this->newClient();
        $jonas->login('Jonas', 'Member-pass-5-x')->assertRedirect('/');
        $jonas->get($this->threadPath($thread))->assertSee('data-quick-reply', false);
        $this->reply($jonas, $thread, 'Now I keep the order here.');
    }

    public function testThePostMenuOffersTheBanAndHiddenThreadsSendNoAlert(): void
    {
        $this->countersMayDrift = true; // hides a thread by hand
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Menu thread');
        $post = $this->reply($jonas, $thread, 'A reply by Jonas.');
        $admin = $this->adminClient();

        $admin->get($this->threadPath($thread))->assertSee("/threads/{$thread}/reply-bans?member=Jonas", false)->assertSee('Stop the author from replying to this thread');
        self::assertGreaterThan(0, $post);

        // A thread waiting for approval cannot be opened by the member: no alert leads there.
        static::$db->update('threads', ['state' => 'moderated'], ['id' => $thread]);
        $admin->post("/threads/{$thread}/reply-bans", ['username' => 'Jonas', 'days' => '1']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM thread_reply_bans'));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'reply_ban'"));
    }

    public function testBansFollowMergesAndEndWithTheThreadOrTheAccount(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->memberClient('Lena');
        $kept = $this->startThread($mira, 'The thread that stays');
        $merged = $this->startThread($mira, 'The thread merged away');
        $admin = $this->adminClient();
        $admin->post("/threads/{$kept}/reply-bans", ['username' => 'Jonas', 'days' => '1']);
        $admin->post("/threads/{$merged}/reply-bans", ['username' => 'Jonas', 'days' => '0', 'reason' => 'For good']);
        $admin->post("/threads/{$merged}/reply-bans", ['username' => 'Lena', 'days' => '7']);
        $admin->post("/threads/{$kept}/reply-bans", ['username' => 'Lena', 'days' => '30']);

        $confirm = $admin->post('/mod/threads', ['ids' => [$kept, $merged], 'action' => 'merge'])->location();
        $admin->post($confirm, ['target' => (string) $kept])->assertRedirect("/threads/{$kept}/");

        // The longer ban applies: Jonas's lasting one, Lena's thirty days.
        $bans = static::$db->keyed('SELECT user_id, thread_id, expires_at, reason FROM thread_reply_bans ORDER BY user_id');
        self::assertSame([$this->userId('Jonas'), $this->userId('Lena')], array_keys($bans));
        self::assertSame([$kept, $kept], array_map(static fn (array $b): int => (int) $b['thread_id'], array_values($bans)));
        self::assertSame(0, (int) $bans[$this->userId('Jonas')]['expires_at']);
        self::assertSame('For good', $bans[$this->userId('Jonas')]['reason']);
        self::assertSame(30 * 86_400, (int) $bans[$this->userId('Lena')]['expires_at'] - $this->clock->timestamp());
        $jonas->post("/threads/{$kept}/reply", ['message' => 'Can I now?'])->assertStatus(403);

        // The member's own data includes the ban; erasing the account removes it and the name in the log.
        $files = $this->exportOf('Jonas', 'Member-pass-5-x');
        self::assertSame([['thread' => 'The thread that stays', 'reason' => 'For good']], array_map(
            static fn (array $b): array => ['thread' => $b['thread'], 'reason' => $b['reason']],
            json_decode($files['reply_bans.json'], true),
        ));
        $this->app()->container->get(AccountEraser::class)->erase($this->user($this->userId('Jonas')));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM thread_reply_bans'));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE details LIKE '%Jonas%'"));

        // Deleting the thread for good removes the rest.
        $admin->post('/posts/' . (int) $this->thread($kept)['first_post_id'] . '/delete', ['hard' => '1'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_reply_bans'));
    }

    private function threadPath(int $id): string
    {
        return "/threads/{$id}/" . Str::slug((string) $this->thread($id)['title']);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }

    /**
     * @return array<string, string>
     */
    private function exportOf(string $name, string $password): array
    {
        $client = $this->newClient();
        $client->login($name, $password)->assertRedirect('/');
        $archive = $client->post('/account/privacy/export', ['export_password' => $password])->assertOk()->body();
        $path = tempnam(sys_get_temp_dir(), 'export');
        file_put_contents($path, $archive);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);
        return $files;
    }
}
