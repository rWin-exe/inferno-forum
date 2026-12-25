<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Moderation\ModerationLog;
use Inferno\Permission\PermissionService;
use Inferno\Privacy\AccountEraser;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Inferno\Warning\WarningRules;
use Time\Duration;

final class CaseFileTest extends ForumTestCase
{
    public function testOnlyStaffWithMemberRightsOpenCaseFilesAndStaffFilesNeedMemberAdmins(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $moder = $this->moderator('Moder');
        $admin = $this->adminClient();
        $miraId = $this->userId('Mira');
        $moderId = $this->userId('Moder');

        $jonas->get("/mod/members/{$miraId}")->assertStatus(403);
        $this->newClient()->get("/mod/members/{$miraId}")->assertRedirect('/login');
        $moder->get("/mod/members/{$miraId}")->assertOk()->assertSee('Case file: Mira')->assertSee('data-kind="joined"');
        $mira->get("/members/{$miraId}/mira")->assertOk()->assertDontSee('data-case-file');
        $moder->get("/members/{$miraId}/mira")->assertOk()->assertSee('data-case-file');

        // Staff files, and one's own, are for those who manage members.
        $moder->get('/mod/members/1')->assertStatus(403)->assertSee('for those who manage members');
        $moder->get("/mod/members/{$moderId}")->assertStatus(403);
        $moder->get('/members/1/admin')->assertOk()->assertDontSee('data-case-file');
        $admin->get("/mod/members/{$moderId}")->assertOk()->assertSee('Case file: Moder');
        $admin->get('/mod/members/999')->assertStatus(404);
    }

    public function testNotesAreKeptForStaffAndOnlyTheirAuthorOrAMemberAdminRemovesThem(): void
    {
        $mira = $this->memberClient('Mira');
        $moder = $this->moderator('Moder');
        $second = $this->moderator('Second');
        $admin = $this->adminClient();
        $miraId = $this->userId('Mira');
        $file = "/mod/members/{$miraId}";

        $moder->post("{$file}/notes", ['note' => "Agreed to keep it civil.\n<script>alert(1)</script>"])->assertRedirect("{$file}#timeline");
        $moder->post("{$file}/notes", ['note' => '   '], ['Referer' => "http://localhost{$file}"])->assertRedirect($file);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM member_notes'));
        $note = (int) $this->scalar('SELECT id FROM member_notes WHERE user_id = ?', [$miraId]);
        self::assertSame($this->userId('Moder'), (int) $this->scalar('SELECT author_user_id FROM member_notes WHERE id = ?', [$note]));

        $page = $second->get($file)->assertOk()->assertSee('Note by Moder')->assertSee('Agreed to keep it civil.')->assertSee('&lt;script&gt;');
        self::assertStringNotContainsString('<script>alert(1)</script>', $page->body());
        self::assertStringNotContainsString("/notes/{$note}/delete", $page->body(), 'Another moderator cannot remove it.');
        $second->post("{$file}/notes/{$note}/delete")->assertStatus(403);
        $moder->get("/members/{$miraId}/mira")->assertSee('1 note');
        $mira->get("/members/{$miraId}/mira")->assertDontSee('1 note')->assertDontSee('Agreed to keep it civil.');
        $mira->post("{$file}/notes", ['note' => 'Sneaky'])->assertStatus(403);

        // A note belongs to its member: it is not removed through another member's file.
        $jonasId = $this->createMember('Jonas')->id;
        $moder->post("/mod/members/{$jonasId}/notes/{$note}/delete")->assertStatus(404);

        $admin->post("{$file}/notes/{$note}/delete")->assertRedirect("{$file}#timeline");
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM member_notes'));
        // That someone else's note is gone is on record; whoever takes their own back need not explain.
        $admin->get("{$file}?show=log")->assertSee('Deleted a staff note')->assertDontSee('Agreed to keep it civil.');
        $moder->post("{$file}/notes", ['note' => 'Second thoughts'])->assertRedirect();
        $own = (int) $this->scalar('SELECT id FROM member_notes WHERE user_id = ?', [$miraId]);
        $moder->get($file)->assertSee("/notes/{$own}/delete");
        $moder->post("{$file}/notes/{$own}/delete")->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM member_notes'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_note_delete'"));
    }

    public function testWhatAdministratorsChangeOnAMemberIsInTheFileForThoseWhoManageMembers(): void
    {
        $mira = $this->createMember('Mira');
        $admin = $this->adminClient();
        $admin->post("/admin/members/{$mira->id}", $this->adminMemberFields($mira->id, ['custom_title' => 'Tea expert']))->assertRedirect();
        $admin->post("/mod/members/{$mira->id}/ban", ['days' => '7', 'reason' => 'Cooling off'])->assertRedirect();
        $admin->post("/admin/members/{$mira->id}/ban", ['lift' => '1'])->assertRedirect();

        $page = $admin->get("/mod/members/{$mira->id}?show=log")->assertOk();
        $page->assertSee('Edited member')->assertSee('<dt>Custom title</dt>')->assertSee('<span class="admin-log__to">Tea expert</span>');
        // Bans are in both logs, and show once.
        self::assertSame(1, substr_count($page->body(), 'Lifted ban'));
        self::assertSame(1, substr_count($page->body(), 'Banned member'));

        // Moderators read what moderators did.
        $this->moderator('Moder')->get("/mod/members/{$mira->id}?show=log")->assertOk()
            ->assertSee('Banned member')->assertDontSee('Edited member')->assertDontSee('admin-log__changes');
        // Whoever manages members but not the moderation log finds the admin side of it.
        $manager = $this->withGroupRight('Manager', 'admin.members');
        $manager->get("/mod/members/{$mira->id}")->assertOk()->assertSee('Edited member')->assertSee('<dt>Custom title</dt>');
    }

    public function testWhatTheBoardDidByItselfSaysSo(): void
    {
        $mira = $this->createMember('Mira');
        $this->app()->container->get(ModerationLog::class)->recordByBoard('post_hold', 'post', 1, 'A thread', $mira->id, ['reporters' => 3]);
        $this->adminClient()->get("/mod/members/{$mira->id}")->assertOk()->assertSee('Held a post after reports')->assertSee('The board')->assertDontSee('</span> by </p>');
    }

    public function testNotesAndBansAreRateLimitedPerModerator(): void
    {
        $miraId = $this->createMember('Mira')->id;
        $moder = $this->moderator('Moder');
        for ($i = 1; $i <= 60; $i++) {
            $moder->post("/mod/members/{$miraId}/notes", ['note' => "Note {$i}"])->assertRedirect();
        }
        $moder->post("/mod/members/{$miraId}/notes", ['note' => 'One too many'])->assertStatus(429);
        $moder->post("/mod/members/{$miraId}/ban", ['days' => '1', 'reason' => 'Too many'])->assertStatus(429);
        self::assertSame(60, (int) $this->scalar('SELECT COUNT(*) FROM member_notes'));
        $this->clock->advance(Duration::fromHours(1));
        $moder->post("/mod/members/{$miraId}/notes", ['note' => 'Later'])->assertRedirect();
    }

    public function testTheTimelineGathersWarningsBansReportsAndNamesNewestFirst(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $admin = $this->adminClient();
        $miraId = $this->userId('Mira');
        $thread = $this->startThread($mira, 'Mira writes');
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);

        $jonas->post("/posts/{$post}/report", ['reason' => 'Rude remark'])->assertRedirect();
        $this->clock->advance(Duration::fromSeconds(60));
        $jonasThread = $this->startThread($jonas, 'Jonas writes');
        $jonasPost = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$jonasThread]);
        $mira->post("/posts/{$jonasPost}/report", ['reason' => 'Off topic'])->assertRedirect();
        $this->clock->advance(Duration::fromSeconds(60));
        $admin->post("/mod/warn/{$miraId}", ['points' => '2', 'reason' => 'Be kind', 'days' => '30', 'post' => (string) $post])->assertRedirect();
        $this->clock->advance(Duration::fromSeconds(60));
        $admin->post("/mod/members/{$miraId}/ban", ['days' => '7', 'reason' => 'Cooling off'])->assertRedirect("/mod/members/{$miraId}");
        $this->clock->advance(Duration::fromSeconds(60));
        $admin->post("/mod/members/{$miraId}/ban", ['lift' => '1'])->assertRedirect("/mod/members/{$miraId}");
        $this->clock->advance(Duration::fromSeconds(60));
        $admin->post("/admin/members/{$miraId}", $this->adminMemberFields($miraId, ['username' => 'Mirabel']))->assertRedirect();

        $page = $admin->get("/mod/members/{$miraId}")->assertOk()->assertSee('Case file: Mirabel')->assertSee('Formerly known as Mira');
        foreach (['Name changed by staff from Mira to Mirabel', 'Lifted ban', 'Banned member', 'Cooling off', 'Warned by Admin: 2 points', 'Be kind', 'Reported content by Jonas', 'Off topic', 'Content of this member was reported (1 report)', 'Latest reason: Rude remark', 'Registered'] as $text) {
            $page->assertSee($text);
        }
        preg_match_all('/<li class="case-entry"[^>]*data-kind="([a-z]+)"/', $page->body(), $kinds);
        self::assertSame(['admin', 'rename', 'action', 'action', 'warning', 'reporter', 'reported', 'joined'], $kinds[1]);
        self::assertLessThan(strpos($page->body(), 'Banned member'), strpos($page->body(), 'Lifted ban'));
        // A warning shows once, with its reason, and not again as a log entry.
        $page->assertDontSee('Warned member');

        $stats = $this->stats($page->body());
        self::assertSame(['Notes' => '0', 'Warnings' => '1', 'Bans' => '1', 'Reported' => '1 1 open', 'Reports filed' => '1', 'Former names' => '1'], $stats);
    }

    public function testEachPartOfTheFileNeedsItsRight(): void
    {
        $mira = $this->memberClient('Mira');
        $miraId = $this->userId('Mira');
        $admin = $this->adminClient();
        $thread = $this->startThread($mira, 'Mira writes');
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);
        $this->memberClient('Jonas')->post("/posts/{$post}/report", ['reason' => 'Rude remark'])->assertRedirect();
        $admin->post("/mod/warn/{$miraId}", ['points' => '1', 'reason' => 'Mind the tone', 'days' => '0'])->assertRedirect();
        $admin->post("/mod/members/{$miraId}/notes", ['note' => 'Watch this one'])->assertRedirect();

        // A group that may only ban: notes, bans and names, but no warnings, reports or other log entries.
        $banner = $this->withGroupRight('Banner', 'moderation.ban');
        $page = $banner->get("/mod/members/{$miraId}")->assertOk()->assertSee('Watch this one');
        $page->assertDontSee('Mind the tone')->assertDontSee('Rude remark')->assertDontSee('Content of this member was reported');
        $page->assertDontSee('show=warnings')->assertDontSee('show=reports')->assertSee('show=log');
        self::assertSame(['Notes', 'Bans', 'Former names'], array_keys($this->stats($page->body())));
        $banner->get("/mod/members/{$miraId}?show=warnings")->assertOk()->assertDontSee('Mind the tone');
        $banner->post("/mod/members/{$miraId}/ban", ['days' => '1', 'reason' => 'Short break'])->assertRedirect();
        $banner->get("/mod/members/{$miraId}?show=log")->assertSee('Banned member')->assertSee('Short break')->assertDontSee('Watch this one');

        // One who may only warn sees warnings, and warnings taken back, but cannot ban.
        $warner = $this->withGroupRight('Warner', 'moderation.warn');
        $warner->get("/mod/members/{$miraId}")->assertOk()->assertSee('Mind the tone')->assertDontSee('name="days"');
        $warner->post("/mod/members/{$miraId}/ban", ['lift' => '1'])->assertStatus(403);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM bans'));

        // Without any of these rights there is no file.
        $this->withGroupRight('Helper', 'forum_mod.lock')->get("/mod/members/{$miraId}")->assertStatus(403);

        // Admins see it all, and can narrow it down.
        $admin->get("/mod/members/{$miraId}?show=warnings")->assertSee('Mind the tone')->assertDontSee('Watch this one');
        $admin->get("/mod/members/{$miraId}?show=reports")->assertSee('Rude remark')->assertDontSee('Mind the tone');
        $admin->get("/mod/members/{$miraId}?show=notes")->assertSee('Watch this one')->assertDontSee('Rude remark');
    }

    public function testModeratorsBanAndLiftAndTheMemberLearnsUntilWhenAndWhy(): void
    {
        $mira = $this->memberClient('Mira');
        $miraId = $this->userId('Mira');
        $moder = $this->moderator('Moder');
        $file = "/mod/members/{$miraId}";

        $moder->post("{$file}/ban", ['days' => '5', 'reason' => 'Nope'], ['Referer' => "http://localhost{$file}"])->assertRedirect($file);
        $moder->post("{$file}/ban", ['days' => '7', 'reason' => ''], ['Referer' => "http://localhost{$file}"])->assertRedirect($file);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM bans'));
        $moder->post("{$file}/ban", ['days' => '7', 'reason' => 'Cooling off'])->assertRedirect($file);
        $ban = $this->row('SELECT * FROM bans WHERE user_id = ?', [$miraId]);
        self::assertNotNull($ban);
        self::assertSame(7 * 86_400, (int) $ban['expires_at'] - $this->clock->timestamp());
        self::assertSame(1, (int) $this->scalar('SELECT is_banned FROM users WHERE id = ?', [$miraId]));
        $log = $this->row("SELECT * FROM moderation_log WHERE action = 'member_ban'");
        self::assertNotNull($log);
        self::assertSame([$miraId, 'Mira', 'Moder'], [(int) $log['content_user_id'], $log['content_title'], $log['username']]);
        self::assertSame(['days' => 7, 'reason' => 'Cooling off'], json_decode((string) $log['details'], true));

        $mira->get('/')->assertSee('Your account has been banned until')->assertSee('Reason: Cooling off');
        $moder->get($file)->assertSee('Banned until')->assertSee('Banned by Moder')->assertSee('Lift ban')->assertDontSee('name="days"');

        // Staff are not banned here.
        $moder->post('/mod/members/1/ban', ['days' => '7', 'reason' => 'Mutiny'])->assertStatus(403);
        $this->adminClient()->post('/mod/members/' . $this->userId('Moder') . '/ban', ['days' => '7', 'reason' => 'Mutiny'])->assertStatus(403);

        $moder->post("{$file}/ban", ['lift' => '1'])->assertRedirect($file);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM bans'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_unban' AND content_user_id = ?", [$miraId]));
        $mira->get('/')->assertDontSee('Your account has been banned');
        $moder->post("{$file}/ban", ['lift' => '1'])->assertRedirect($file);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_unban'"), 'Lifting no ban records nothing.');

        // A permanent ban says so; bans from the admin area reach the moderation log too.
        $admin = $this->adminClient();
        $admin->post("/admin/members/{$miraId}/ban", ['days' => '0', 'reason' => 'For good'])->assertRedirect();
        $mira->get('/')->assertSee('Your account has been banned.')->assertSee('Reason: For good');
        $moder->get($file)->assertSee('Banned until the ban is lifted.');
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_ban'"));
        $admin->get('/mod/log')->assertSee('Until lifted');
    }

    public function testBansAtTheWarningThresholdAreLoggedWithThePoints(): void
    {
        $miraId = $this->createMember('Mira')->id;
        $this->app()->container->get(WarningRules::class)->addStep(10, 'ban', 'days', 3);
        $admin = $this->adminClient();
        $admin->post("/mod/warn/{$miraId}", ['points' => '12', 'reason' => 'Way over the line', 'days' => '0'])->assertRedirect();
        $log = $this->row("SELECT * FROM moderation_log WHERE action = 'member_ban'");
        self::assertNotNull($log, 'The ban at the threshold is in the moderation log.');
        $details = json_decode((string) $log['details'], true);
        self::assertIsArray($details);
        self::assertSame(['days' => 3, 'warning_points' => 12], array_intersect_key($details, ['days' => 0, 'warning_points' => 0]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_ban'"));
        $admin->get("/mod/members/{$miraId}?show=log")->assertSee('Warning points: 12');
    }

    public function testAddressesAndOtherAccountsOnThemNeedTheRightToSeeAddressesEverywhere(): void
    {
        $mira = $this->memberClient('Mira');
        $twin = $this->memberClient('Twin');
        $this->memberClient('Stranger');
        $admin = $this->adminClient();
        $moder = $this->moderator('Moder');
        $miraId = $this->userId('Mira');
        $twinId = $this->userId('Twin');
        $thread = $this->startThread($mira, 'Hello from Mira');
        $this->reply($twin, $thread, 'Hello from the twin');
        foreach (static::$db->column('SELECT DISTINCT user_id FROM login_log') as $userId) {
            static::$db->execute('UPDATE login_log SET ip = ? WHERE user_id = ?', ['198.51.100.' . (int) $userId, (int) $userId]);
        }
        static::$db->execute('UPDATE posts SET ip = ? WHERE user_id IN (?)', ['203.0.113.7', [$miraId, $twinId]]);

        $page = $admin->get("/mod/members/{$miraId}")->assertOk()->assertSee('IP addresses');
        $page->assertSee('203.0.113.7')->assertSee('1 post')->assertSee("198.51.100.{$miraId}")->assertSee('1 sign-in');
        $page->assertSee('Other accounts on these addresses')->assertSee('1 shared address')->assertDontSee('Stranger');
        $page->assertSee('href="/mod/members/' . $twinId . '"');
        self::assertSame(1, substr_count($page->body(), 'data-shared-accounts'));

        // Moderators see addresses only where they may see them in every forum.
        $moder->get("/mod/members/{$miraId}")->assertSee('203.0.113.7');
        static::$db->insert('permission_entries', ['group_id' => SystemGroup::Moderator->value, 'node_id' => self::GENERAL, 'permission' => 'forum_mod.view_ips', 'value' => 3], idColumn: null);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $moder->get("/mod/members/{$miraId}")->assertOk()->assertDontSee('203.0.113.7')->assertDontSee('IP addresses');
    }

    public function testReportsFromForumsAModeratorCannotReadStayOutOfTheFile(): void
    {
        $mira = $this->memberClient('Mira');
        $miraId = $this->userId('Mira');
        $thread = $this->startThread($mira, 'Hidden feedback', node: 10);
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);
        $this->memberClient('Jonas')->post("/posts/{$post}/report", ['reason' => 'Secret reason'])->assertRedirect();
        $report = (int) $this->scalar('SELECT id FROM reports');
        $moder = $this->moderator('Moder');
        $moder->get("/mod/members/{$miraId}?show=reports")->assertSee('Secret reason');
        $moder->get("/mod/reports/{$report}")->assertOk();

        static::$db->insert('permission_entries', ['group_id' => SystemGroup::Moderator->value, 'node_id' => 10, 'permission' => 'forum.view', 'value' => 3], idColumn: null);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $moder->get("/mod/members/{$miraId}?show=reports")->assertOk()->assertDontSee('Secret reason')->assertDontSee('Hidden feedback');
        $moder->get("/mod/reports/{$report}")->assertStatus(404);
        $moder->post("/mod/reports/{$report}", ['state' => 'resolved', 'comment' => ''])->assertStatus(404);
        $moder->get('/mod/reports')->assertDontSee('Hidden feedback');
        $moder->get('/mod')->assertDontSee('Hidden feedback');
        self::assertSame(['Notes' => '0', 'Warnings' => '0', 'Bans' => '0', 'Reported' => '0', 'Reports filed' => '0', 'Former names' => '0'], $this->stats($moder->get("/mod/members/{$miraId}")->body()));
        $this->adminClient()->get("/mod/members/{$miraId}?show=reports")->assertSee('Secret reason');
    }

    public function testErasingAnAccountRemovesNotesAboutItAndAnonymizesThoseItWrote(): void
    {
        $miraId = $this->createMember('Mira')->id;
        $moder = $this->moderator('Moder');
        $moderId = $this->userId('Moder');
        $moder->post("/mod/members/{$miraId}/notes", ['note' => 'About Mira'])->assertRedirect();
        $jonasId = $this->createMember('Jonas')->id;
        $moder->post("/mod/members/{$jonasId}/notes", ['note' => 'About Jonas'])->assertRedirect();
        $moder->post("/mod/members/{$miraId}/ban", ['days' => '1', 'reason' => 'Mira was rude'])->assertRedirect();

        $eraser = $this->app()->container->get(AccountEraser::class);
        $eraser->erase($this->user($miraId));
        self::assertSame(['About Jonas'], array_map(strval(...), static::$db->column('SELECT body FROM member_notes')));
        self::assertNull($this->row("SELECT * FROM moderation_log WHERE content_type = 'user' AND content_id = ? AND (content_title = 'Mira' OR details IS NOT NULL)", [$miraId]));

        $eraser->erase($this->user($moderId));
        $note = $this->row('SELECT * FROM member_notes');
        self::assertNotNull($note);
        self::assertSame(0, (int) $note['author_user_id']);
        self::assertNotSame('Moder', $note['author_username']);
    }

    private function moderator(string $name): TestClient
    {
        $password = 'Member-pass-' . strlen($name) . '-x';
        $this->createMember($name, $password, SystemGroup::Moderator->value);
        return $this->signIn($name, $password);
    }

    /** A registered member who also belongs to a group with one more right. */
    private function withGroupRight(string $name, string $permission): TestClient
    {
        $member = $this->createMember($name, 'Member-pass-' . strlen($name) . '-x');
        $group = static::$db->insert('user_groups', ['title' => "{$name} group", 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        static::$db->insert('permission_entries', ['group_id' => $group, 'node_id' => 0, 'permission' => $permission, 'value' => 1], idColumn: null);
        static::$db->insert('user_group_members', ['user_id' => $member->id, 'group_id' => $group], idColumn: null);
        $combination = $this->app()->container->get(PermissionService::class)->combinationIdFor([SystemGroup::Registered->value, $group]);
        static::$db->update('users', ['permission_combination_id' => $combination], ['id' => $member->id]);
        return $this->signIn($name, 'Member-pass-' . strlen($name) . '-x');
    }

    private function signIn(string $name, string $password): TestClient
    {
        $client = $this->newClient();
        $client->login($name, $password)->assertRedirect('/');
        return $client;
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    /**
     * The counts at the top of a case file, by label.
     *
     * @return array<string, string>
     */
    private function stats(string $body): array
    {
        preg_match('~<dl class="card profile-stats case-file__stats".*?</dl>~s', $body, $list);
        preg_match_all('~<dt>(.*?)</dt><dd>(.*?)</dd>~s', $list[0] ?? '', $pairs, PREG_SET_ORDER);
        $stats = [];
        foreach ($pairs as [, $label, $value]) {
            $stats[html_entity_decode($label)] = trim((string) preg_replace('/\s+/', ' ', strip_tags($value)));
        }
        return $stats;
    }

    /**
     * @param array<string, string> $changes
     * @return array<string, string>
     */
    private function adminMemberFields(int $id, array $changes): array
    {
        $user = $this->user($id);
        return [
            'username' => $user->username,
            'email' => $user->email,
            'primary_group_id' => (string) $user->primaryGroupId,
            'custom_title' => $user->customTitle,
            'state' => $user->state->value,
            ...$changes,
        ];
    }
}
