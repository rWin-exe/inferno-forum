<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Privacy\AccountEraser;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Inferno\Warning\WarningService;
use Time\Duration;

final class WarningTest extends ForumTestCase
{
    public function testModeratorsWarnMembersWhoSeeWhy(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Heated debate');
        $post = (int) $this->thread($thread)['first_post_id'];
        $admin = $this->adminClient();

        $admin->get('/mod/warn/' . $this->userId('Mira') . "?post={$post}")->assertOk()->assertSee('About: Heated debate');
        $warned = $admin->post('/mod/warn/' . $this->userId('Mira'), ['post' => (string) $post, 'reason' => 'Personal attacks', 'points' => '3', 'days' => '30'])
            ->assertRedirect("/posts/{$post}");
        $admin->follow($warned)->assertOk()->assertSee('Mira has been warned.'); // through the post's link to its thread

        self::assertSame(3, $this->points('Mira'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'warning'"));
        self::assertSame(['member_warn'], static::$db->column("SELECT action FROM moderation_log WHERE action = 'member_warn'"));
        $mira->get('/account/warnings')->assertOk()->assertSee('Personal attacks')->assertSee('3 points')->assertSee('About: Heated debate');
        $mira->get('/alerts')->assertSee('gave you a warning: “Personal attacks”');
    }

    public function testOnlyModeratorsWarnAndNeverStaff(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');

        $mira->get('/mod/warn/' . $this->userId('Jonas'))->assertStatus(403);
        $mira->post('/mod/warn/' . $this->userId('Jonas'), ['reason' => 'Because', 'points' => '5'])->assertStatus(403);
        $this->adminClient()->post('/mod/warn/1', ['reason' => 'Self', 'points' => '1'])->assertStatus(403);
        $this->adminClient()->post('/mod/warn/' . $this->userId('Jonas'), ['reason' => '', 'points' => '1'])->assertRedirect();

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM warnings'));
    }

    public function testStepsHoldPostsForApprovalAndThenBan(): void
    {
        $admin = $this->adminClient();
        $this->addStep($admin, 3, 'hold', 'points');
        $this->addStep($admin, 6, 'ban', 'days', 2);
        $mira = $this->memberClient('Mira');
        $miraId = $this->userId('Mira');

        $warned = $admin->post("/mod/warn/{$miraId}", ['reason' => 'Off topic', 'points' => '3', 'days' => '30'])->assertRedirect();
        $admin->follow($warned)->assertSee('Mira has been warned and now has 3 active points: New posts need approval while the points stay this high.');
        $held = $this->startThread($mira, 'After the warning');
        self::assertSame('moderated', $this->thread($held)['state']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM posting_holds'), 'A hold for as long as the points needs nothing stored.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM bans'));
        $mira->get('/account/warnings')->assertSee('while you have 3 or more active warning points')->assertSee('data-own-steps');

        $admin->post("/mod/warn/{$miraId}", ['reason' => 'Insults', 'points' => '3', 'days' => '30']);
        $ban = $this->row('SELECT * FROM bans WHERE user_id = ?', [$miraId]);
        self::assertNotNull($ban);
        self::assertSame(2 * 86_400, (int) $ban['expires_at'] - (int) $ban['created_at']);
        self::assertSame('Reached 6 warning points', $ban['reason']);

        // Further points pass no step: the ban stays as it was.
        $this->clock->advance(Duration::fromSeconds(3600));
        $this->adminClient()->post("/mod/warn/{$miraId}", ['reason' => 'More insults', 'points' => '2', 'days' => '30'])->assertRedirect();
        self::assertSame($ban, $this->row('SELECT * FROM bans WHERE user_id = ?', [$miraId]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_ban'"));
        self::assertSame(8, $this->points('Mira'));
    }

    public function testStepsNeverShortenARestrictionAlreadyInPlace(): void
    {
        $admin = $this->adminClient();
        $this->addStep($admin, 2, 'hold', 'permanent');
        $this->addStep($admin, 4, 'hold', 'days', 3);
        $this->addStep($admin, 6, 'ban', 'days', 2);
        foreach (['Mira', 'Jonas', 'Lena'] as $name) {
            $this->memberClient($name);
        }
        $moder = $this->moderator('Moder');
        $moder->post('/mod/members/' . $this->userId('Mira') . '/ban', ['days' => '0', 'reason' => 'Ban evasion'])->assertRedirect();
        $moder->post('/mod/members/' . $this->userId('Jonas') . '/ban', ['days' => '7', 'reason' => 'Cooling off'])->assertRedirect();
        $moder->post('/mod/members/' . $this->userId('Lena') . '/ban', ['days' => '1', 'reason' => 'Short break'])->assertRedirect();
        $bans = static fn (): array => static::$db->keyed('SELECT user_id, expires_at, reason FROM bans');
        $before = $bans();

        // Six points at once pass all three steps.
        $warned = $moder->post('/mod/warn/' . $this->userId('Mira'), ['reason' => 'Everything at once', 'points' => '6'])->assertRedirect();
        $moder->follow($warned)->assertSee('Mira has been warned and now has 6 active points: New posts need approval until a moderator lifts it.');
        self::assertSame(0, (int) $this->scalar('SELECT expires_at FROM posting_holds WHERE user_id = ?', [$this->userId('Mira')]), 'The shorter hold leaves the one until lifted.');
        self::assertSame(['expires_at' => 0, 'reason' => 'Ban evasion'], $this->ban($bans(), 'Mira'));

        $moder->post('/mod/warn/' . $this->userId('Jonas'), ['reason' => 'Everything at once', 'points' => '6'])->assertRedirect();
        self::assertSame($this->ban($before, 'Jonas'), $this->ban($bans(), 'Jonas'), 'Seven days are longer than the step’s two.');

        $moder->post('/mod/warn/' . $this->userId('Lena'), ['reason' => 'Everything at once', 'points' => '6'])->assertRedirect();
        self::assertSame(['expires_at' => $this->clock->timestamp() + 2 * 86_400, 'reason' => 'Reached 6 warning points'], $this->ban($bans(), 'Lena'));

        self::assertSame(3, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_hold'"), 'One hold each, never replaced by a shorter one.');
        self::assertSame(4, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_ban'"), 'The three by hand and the one that lengthened Lena’s.');

        // Erasing an account takes its warnings and holds along.
        $this->app()->container->get(AccountEraser::class)->erase($this->user($this->userId('Mira')));
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM posting_holds'));
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM warnings'));
    }

    public function testWithdrawnWarningsStayOnRecordButStopCounting(): void
    {
        $admin = $this->adminClient();
        $this->addStep($admin, 3, 'hold', 'points');
        $mira = $this->memberClient('Mira');
        $miraId = $this->userId('Mira');
        $moder = $this->moderator('Moder');

        $moder->post("/mod/warn/{$miraId}", ['reason' => 'Off topic', 'points' => '3'])->assertRedirect();
        self::assertSame('moderated', $this->thread($this->startThread($mira, 'While held'))['state']);
        $warning = (int) $this->scalar('SELECT id FROM warnings WHERE user_id = ?', [$miraId]);

        $mira->post("/mod/warnings/{$warning}/withdraw")->assertStatus(403);
        $moder->post("/mod/warnings/{$warning}/withdraw")->assertRedirect("/mod/warn/{$miraId}");
        self::assertSame(0, $this->points('Mira'));
        self::assertSame('visible', $this->thread($this->startThread($mira, 'After the withdrawal'))['state']);
        $mira->get('/alerts')->assertSee('Moder withdrew your warning “Off topic”.');
        $mira->get('/account/warnings')->assertSee('Off topic')->assertSee('Withdrawn')->assertDontSee('need a moderator’s approval');

        // A second time changes nothing.
        $moder->post("/mod/warnings/{$warning}/withdraw")->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'warning_withdraw'"));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'warning_withdrawn'"));
        $moder->get("/mod/warn/{$miraId}")->assertSee('Off topic')->assertSee('Withdrawn by Moder');
        $moder->get("/mod/members/{$miraId}")->assertSee('Withdrawn by Moder');

        // The record keeps whoever withdrew it, even after that account is erased.
        $this->app()->container->get(AccountEraser::class)->erase($this->user($this->userId('Moder')));
        $row = $this->row('SELECT withdrawn_at, withdrawn_by_user_id, withdrawn_by_username FROM warnings WHERE id = ?', [$warning]);
        self::assertNotNull($row);
        self::assertGreaterThan(0, (int) $row['withdrawn_at']);
        self::assertSame(0, (int) $row['withdrawn_by_user_id']);
        self::assertNotSame('Moder', $row['withdrawn_by_username']);
    }

    public function testPresetsFillInTheReasonPointsExpiryAndMessage(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/warnings/presets/create', ['title' => 'Spam', 'points' => '2', 'expiry_days' => '10', 'member_message' => 'Please read the posting rules.', 'display_order' => '10'])
            ->assertRedirect('/admin/warnings');
        $preset = (int) $this->scalar("SELECT id FROM warning_presets WHERE title = 'Spam'");
        $mira = $this->memberClient('Mira');
        $miraId = $this->userId('Mira');

        $admin->get("/mod/warn/{$miraId}")->assertOk()->assertSee('Spam')->assertSee('Please read the posting rules.');
        $missing = $admin->postJson("/mod/warn/{$miraId}", ['reason' => '', 'points' => '1'])->assertStatus(422)->json();
        self::assertSame(['preset'], array_keys($missing['errors']));
        $admin->postJson("/mod/warn/{$miraId}", ['preset' => '999'])->assertStatus(422);

        $admin->post("/mod/warn/{$miraId}", ['preset' => (string) $preset, 'reason' => 'Ignored', 'points' => '50'])->assertRedirect();
        $warning = $this->row('SELECT * FROM warnings WHERE user_id = ?', [$miraId]);
        self::assertNotNull($warning);
        self::assertSame(['Spam', 2, 10 * 86_400, 'Please read the posting rules.', $preset], [
            $warning['reason'], (int) $warning['points'], (int) $warning['expires_at'] - (int) $warning['created_at'], $warning['member_message'], (int) $warning['preset_id'],
        ]);

        // A message of their own replaces the prepared one.
        $admin->post("/mod/warn/{$miraId}", ['preset' => (string) $preset, 'member_message' => 'Second time this week.'])->assertRedirect();
        self::assertSame('Second time this week.', $this->scalar('SELECT member_message FROM warnings WHERE user_id = ? ORDER BY id DESC', [$miraId]));
        $mira->get('/account/warnings')->assertSee('Please read the posting rules.')->assertSee('Second time this week.');

        // The preset can change or go; the warnings given with it keep what they said.
        $admin->post("/admin/warnings/presets/{$preset}/edit", ['title' => 'Advertising', 'points' => '3', 'expiry_days' => '10', 'member_message' => '', 'display_order' => '10'])
            ->assertRedirect('/admin/warnings');
        $admin->get('/admin/warnings')->assertSee('Advertising')->assertDontSee('Please read the posting rules.');
        $admin->post("/admin/warnings/presets/{$preset}/delete")->assertRedirect('/admin/warnings');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM warning_presets'));
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM warnings WHERE reason = 'Spam'"));
        self::assertSame(['warning_preset_create', 'warning_preset_update', 'warning_preset_delete'], static::$db->column("SELECT action FROM admin_log WHERE target_type = 'warning_preset' ORDER BY id"));
    }

    public function testStaffNotesStayWithStaffAndPostNotesShowUntilWithdrawn(): void
    {
        $mira = $this->memberClient('Mira');
        $miraId = $this->userId('Mira');
        $thread = $this->startThread($mira, 'Heated debate');
        $post = (int) $this->thread($thread)['first_post_id'];
        $moder = $this->moderator('Moder');

        $moder->post("/mod/warn/{$miraId}", [
            'post' => (string) $post, 'reason' => 'Insults', 'points' => '1',
            'member_message' => 'Keep it about the topic.', 'staff_note' => 'Third heated thread this month.', 'public_note' => 'This post broke the rule on insults.',
        ])->assertRedirect("/posts/{$post}");

        $guest = $this->newClient();
        $guest->follow($guest->get("/threads/{$thread}"))->assertOk()->assertSee('This post broke the rule on insults.')->assertSee('data-warning-note')->assertDontSee('Third heated thread');
        $mira->get('/account/warnings')->assertSee('Keep it about the topic.')->assertDontSee('Third heated thread');
        $moder->get("/mod/warn/{$miraId}")->assertSee('Third heated thread this month.');
        $moder->get("/mod/members/{$miraId}")->assertSee('Third heated thread this month.');

        $files = $this->exportOf('Mira', 'Member-pass-4-x');
        $exported = json_decode($files['warnings.json'], true);
        self::assertSame('Keep it about the topic.', $exported[0]['message']);
        self::assertSame('This post broke the rule on insults.', $exported[0]['note_under_post']);
        self::assertStringNotContainsString('Third heated thread', implode("\n", $files));

        // Withdrawn, the note under the post goes, also for guests served from the page cache.
        $warning = (int) $this->scalar('SELECT id FROM warnings WHERE user_id = ?', [$miraId]);
        $moder->post("/mod/warnings/{$warning}/withdraw", ['return' => "/mod/members/{$miraId}"])->assertRedirect("/mod/members/{$miraId}");
        $guest->follow($guest->get("/threads/{$thread}"))->assertOk()->assertDontSee('This post broke the rule on insults.');

        // Too long a note is refused, and a note under nothing is not kept.
        $moder->postJson("/mod/warn/{$miraId}", ['post' => (string) $post, 'reason' => 'Again', 'points' => '1', 'public_note' => str_repeat('x', 301)])->assertStatus(422);
        $moder->post("/mod/warn/{$miraId}", ['reason' => 'Without a post', 'points' => '1', 'public_note' => 'Nowhere to show this'])->assertRedirect();
        self::assertSame('', $this->scalar("SELECT public_note FROM warnings WHERE reason = 'Without a post'"));

        // Of two warnings about a post, the note of the one still standing shows; the account's erasure takes it along.
        $moder->post("/mod/warn/{$miraId}", ['post' => (string) $post, 'reason' => 'First', 'points' => '1', 'public_note' => 'The first note.'])->assertRedirect();
        $moder->post("/mod/warn/{$miraId}", ['post' => (string) $post, 'reason' => 'Second', 'points' => '1', 'public_note' => 'The second note.'])->assertRedirect();
        self::assertSame('The second note.', $this->scalar('SELECT warning_note FROM posts WHERE id = ?', [$post]));
        $moder->post('/mod/warnings/' . $this->scalar("SELECT id FROM warnings WHERE reason = 'Second'") . '/withdraw')->assertRedirect();
        self::assertSame('The first note.', $this->scalar('SELECT warning_note FROM posts WHERE id = ?', [$post]));
        $this->app()->container->get(AccountEraser::class)->erase($this->user($miraId));
        self::assertSame('', $this->scalar('SELECT warning_note FROM posts WHERE id = ?', [$post]));
    }

    public function testModeratorsLiftAHoldOnTheCaseFile(): void
    {
        $admin = $this->adminClient();
        $this->addStep($admin, 2, 'hold', 'days', 5);
        $mira = $this->memberClient('Mira');
        $miraId = $this->userId('Mira');
        $moder = $this->moderator('Moder');

        $moder->post("/mod/warn/{$miraId}", ['reason' => 'Spam links', 'points' => '2'])->assertRedirect();
        $hold = $this->row('SELECT * FROM posting_holds WHERE user_id = ?', [$miraId]);
        self::assertNotNull($hold);
        self::assertSame(5 * 86_400, (int) $hold['expires_at'] - (int) $hold['created_at']);
        self::assertSame('Reached 2 warning points', $hold['reason']);
        self::assertSame('moderated', $this->thread($this->startThread($mira, 'Held one'))['state']);
        $moder->get("/mod/members/{$miraId}")->assertSee('data-hold')->assertSee("/mod/members/{$miraId}/hold/lift");
        $mira->get('/account/warnings')->assertSee('Your new posts need a moderator’s approval until');

        $mira->post("/mod/members/{$miraId}/hold/lift")->assertStatus(403);
        $moder->post("/mod/members/{$miraId}/hold/lift")->assertRedirect("/mod/members/{$miraId}");
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM posting_holds'));
        self::assertSame(2, $this->points('Mira'), 'Lifting the hold leaves the warning as it is.');
        self::assertSame('visible', $this->thread($this->startThread($mira, 'Free again'))['state']);
        $moder->post("/mod/members/{$miraId}/hold/lift")->assertRedirect();
        self::assertSame(['member_hold', 'member_hold_lift'], static::$db->column("SELECT action FROM moderation_log WHERE action IN ('member_hold', 'member_hold_lift') ORDER BY id"));
        $moder->get("/mod/members/{$miraId}")->assertDontSee('data-hold');
    }

    public function testHoldsForSomeDaysEndOnTheirOwn(): void
    {
        $admin = $this->adminClient();
        $this->addStep($admin, 2, 'hold', 'days', 1);
        $this->memberClient('Mira');
        $miraId = $this->userId('Mira');
        $admin->post("/mod/warn/{$miraId}", ['reason' => 'Spam links', 'points' => '2'])->assertRedirect();
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM posting_holds'));

        $this->clock->advance(Duration::fromSeconds(86_400 + 60));
        $mira = $this->newClient();
        $mira->login('Mira', 'Member-pass-4-x')->assertRedirect('/');
        self::assertSame('visible', $this->thread($this->startThread($mira, 'A day later'))['state']);
        $this->app()->container->get(WarningService::class)->expire();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM posting_holds'));
    }

    public function testWarningsExpireAndCanBeWithdrawn(): void
    {
        $this->memberClient('Mira');
        $admin = $this->adminClient();
        $admin->post('/mod/warn/' . $this->userId('Mira'), ['reason' => 'Short one', 'points' => '2', 'days' => '1']);
        $admin->post('/mod/warn/' . $this->userId('Mira'), ['reason' => 'Lasting one', 'points' => '5', 'days' => '0']);
        self::assertSame(7, $this->points('Mira'));

        $this->clock->advance(Duration::fromSeconds(2 * 86_400));
        self::assertSame(5, $this->app()->container->get(WarningService::class)->activePoints($this->userId('Mira')), 'Past its expiry a warning stops counting before the clean-up marks it.');
        self::assertSame(1, $this->app()->container->get(WarningService::class)->expire());
        self::assertSame(5, $this->points('Mira'));

        $lasting = (int) $this->scalar("SELECT id FROM warnings WHERE reason = 'Lasting one'");
        $admin = $this->adminClient(); // the earlier session has expired in the meantime
        $admin->post("/mod/warnings/{$lasting}/withdraw")->assertRedirect('/mod/warn/' . $this->userId('Mira'));
        self::assertSame(0, $this->points('Mira'));
        $admin->get('/mod/warn/' . $this->userId('Mira'))->assertSee('Short one')->assertSee('Expired')->assertSee('Lasting one')->assertSee('Withdrawn');
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM warnings'), 'Nothing is deleted.');
    }

    public function testAdministratorsSetUpTheSteps(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/warnings')->assertOk()->assertSee('data-step-form');
        $this->addStep($admin, 5, 'hold', 'points');

        $error = static fn (TestClient $client, array $step): array => $client->postJson('/admin/warnings/steps', $step)->assertStatus(422)->json()['errors'];
        self::assertArrayHasKey('duration', $error($admin, ['points' => '8', 'action' => 'ban', 'duration' => 'points']));
        self::assertArrayHasKey('points', $error($admin, ['points' => '5', 'action' => 'hold', 'duration' => 'days', 'days' => '3']));
        self::assertArrayHasKey('points', $error($admin, ['points' => '0', 'action' => 'hold', 'duration' => 'points']));
        self::assertArrayHasKey('points', $error($admin, ['points' => '1001', 'action' => 'ban', 'duration' => 'permanent']));
        self::assertArrayHasKey('days', $error($admin, ['points' => '8', 'action' => 'ban', 'duration' => 'days', 'days' => '0']));
        self::assertArrayHasKey('action', $error($admin, ['points' => '8', 'action' => 'delete', 'duration' => 'permanent']));
        $this->addStep($admin, 5, 'ban', 'permanent');

        $moder = $this->moderator('Moder');
        $moder->get('/admin/warnings')->assertStatus(403);
        $moder->post('/admin/warnings/steps', ['points' => '9', 'action' => 'ban', 'duration' => 'permanent'])->assertStatus(403);
        $step = (int) $this->scalar("SELECT id FROM warning_steps WHERE action = 'ban'");
        $moder->post("/admin/warnings/steps/{$step}/delete")->assertStatus(403);
        $moder->post('/admin/warnings/presets/create', ['title' => 'Mine', 'points' => '1'])->assertStatus(403);

        $admin->post("/admin/warnings/steps/{$step}/delete")->assertRedirect('/admin/warnings');
        self::assertSame([[5, 'hold', 'points']], array_map(
            static fn (array $row): array => [(int) $row['points'], $row['action'], $row['duration']],
            static::$db->select('SELECT points, action, duration FROM warning_steps'),
        ));
        self::assertSame(['warning_step_create', 'warning_step_create', 'warning_step_delete'], static::$db->column("SELECT action FROM admin_log WHERE target_type = 'warning_step' ORDER BY id"));
        $admin->get('/admin/log')->assertOk()->assertSee('Deleted warning step')->assertSee('Until lifted');
    }

    private function addStep(TestClient $admin, int $points, string $action, string $duration, int $days = 0): void
    {
        $admin->post('/admin/warnings/steps', ['points' => (string) $points, 'action' => $action, 'duration' => $duration, 'days' => (string) $days])
            ->assertRedirect('/admin/warnings');
    }

    /**
     * @param array<array-key, array<string, mixed>> $bans by member id
     * @return array{expires_at: int, reason: string}
     */
    private function ban(array $bans, string $name): array
    {
        $ban = $bans[$this->userId($name)] ?? [];
        return ['expires_at' => (int) ($ban['expires_at'] ?? -1), 'reason' => (string) ($ban['reason'] ?? '')];
    }

    private function moderator(string $name): TestClient
    {
        $password = 'Member-pass-' . strlen($name) . '-x';
        $this->createMember($name, $password, SystemGroup::Moderator->value);
        $client = $this->newClient();
        $client->login($name, $password)->assertRedirect('/');
        return $client;
    }

    /**
     * The files of the member's data export, by name.
     *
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

    private function points(string $username): int
    {
        return (int) $this->scalar('SELECT warning_points FROM users WHERE username = ?', [$username]);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
