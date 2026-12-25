<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Moderation\ThreadSchedules;
use Inferno\Permission\PermissionService;
use Inferno\Privacy\AccountEraser;
use Inferno\Support\Str;
use Inferno\System\BackgroundTasks;
use Inferno\User\SystemGroup;
use Time\Duration;

final class ThreadScheduleTest extends ForumTestCase
{
    private const int OFF_TOPIC = 7;

    public function testAPlannedLockHappensWithTheBackgroundTasks(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Sign-ups until ten');
        $admin = $this->adminClient();

        $admin->get("/threads/{$thread}/schedule")->assertOk()->assertSee('No changes are planned for this thread.')->assertSee('In your time zone (UTC)');
        $admin->post("/threads/{$thread}/schedule", ['action' => 'lock', 'run_at' => $this->local(2 * 3600)])->assertRedirect("/threads/{$thread}/schedule");

        $row = $this->row('SELECT * FROM thread_schedules WHERE thread_id = ?', [$thread]);
        self::assertNotNull($row);
        self::assertSame(['lock', strtotime('2027-01-15 10:00:00 UTC'), 1], [$row['action'], (int) $row['run_at'], (int) $row['created_by_user_id']]);
        $admin->get("/threads/{$thread}/schedule")->assertSee('Lock thread')->assertSee('Admin')->assertDontSee('No changes are planned');
        $admin->get($this->threadPath($thread))->assertSee('Scheduled changes <span class="count-pill">1</span>', false);
        $mira->get($this->threadPath($thread))->assertSee('This thread will be locked on <time datetime="2027-01-15T')->assertSee('data-moment="medium">Jan 15, 2027')->assertDontSee('/schedule');
        $admin->get('/mod/log')->assertSee('Planned a thread change')->assertSee('Change: Lock thread')->assertSee('When: 2027-01-15 10:00 UTC');

        // Not yet: nothing happens before the time.
        self::assertSame(0, $this->app()->container->get(ThreadSchedules::class)->runDue());

        $this->clock->advance(Duration::fromSeconds(2 * 3600));
        $this->app()->container->get(BackgroundTasks::class)->run('thread_schedules');
        self::assertSame(1, (int) $this->thread($thread)['is_locked']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_schedules'));
        $lock = $this->row("SELECT * FROM moderation_log WHERE action = 'thread_lock'");
        self::assertNotNull($lock);
        self::assertSame([1, ['scheduled' => true]], [(int) $lock['user_id'], json_decode((string) $lock['details'], true)]);
        $this->adminClient()->get('/mod/log')->assertSee('Planned in advance: Yes');
    }

    public function testAThreadCatchesUpWhenItIsOpened(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Closed for the night');
        static::$db->update('threads', ['is_locked' => true], ['id' => $thread]);
        $admin = $this->adminClient();
        $admin->post("/threads/{$thread}/schedule", ['action' => 'unlock', 'run_at' => $this->local(3600)]);
        $mira->get($this->threadPath($thread))->assertSee('This thread will be opened for replies again on');

        $this->clock->advance(Duration::fromSeconds(3600));
        $mira->get($this->threadPath($thread))->assertOk()->assertSee('data-quick-reply', false)->assertDontSee('will be opened for replies again');
        self::assertSame(0, (int) $this->thread($thread)['is_locked']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_schedules'));
        $this->reply($mira, $thread, 'Good morning, everyone.');
    }

    public function testTimesAreReadInTheModeratorsTimeZone(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Across time zones');
        static::$db->update('users', ['timezone' => 'Europe/Berlin'], ['id' => 1]);
        $admin = $this->adminClient();

        // 12:00 in Berlin in January is 11:00 UTC, three hours after the test clock's 08:00.
        $admin->get("/threads/{$thread}/schedule")->assertSee('In your time zone (Europe/Berlin)')->assertSee('min="2027-01-15T09:01"', false);
        $admin->post("/threads/{$thread}/schedule", ['action' => 'stick', 'run_at' => '2027-01-15T12:00']);
        self::assertSame(strtotime('2027-01-15 11:00:00 UTC'), (int) $this->scalar('SELECT run_at FROM thread_schedules'));
        // A browser may send seconds as well.
        $admin->post("/threads/{$thread}/schedule", ['action' => 'unstick', 'run_at' => '2027-01-15T13:30:00']);
        self::assertSame(strtotime('2027-01-15 12:30:00 UTC'), (int) $this->scalar("SELECT run_at FROM thread_schedules WHERE action = 'unstick'"));
    }

    public function testPlansAreChecked(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Checked plans');
        $form = "/threads/{$thread}/schedule";

        $mira->get($form)->assertStatus(403);
        $mira->post($form, ['action' => 'lock', 'run_at' => $this->local(3600)])->assertStatus(403);
        $this->newClient()->get($form)->assertRedirect('/login');

        $admin = $this->adminClient();
        $cases = [
            [['action' => 'lock', 'run_at' => $this->local(-3600)], 'Choose a time at least a minute from now.'],
            [['action' => 'lock', 'run_at' => $this->local(30)], 'Choose a time at least a minute from now.'],
            [['action' => 'lock', 'run_at' => '2027-02-30T10:00'], 'Enter a date and time.'],
            [['action' => 'lock', 'run_at' => 'tomorrow'], 'Enter a date and time.'],
            [['action' => 'lock', 'run_at' => $this->local(366 * 86_400)], 'Choose a time within the next 365 days.'],
            [['action' => 'delete', 'run_at' => $this->local(3600)], 'Choose a change you may make in this forum.'],
            [['action' => 'move', 'run_at' => $this->local(3600), 'node_id' => (string) self::GENERAL], 'Choose a forum.'],
            [['action' => 'move', 'run_at' => $this->local(3600), 'node_id' => '4'], 'Choose a forum.'],
            [['action' => 'move', 'run_at' => $this->local(3600), 'node_id' => '999'], 'Choose a forum.'],
        ];
        foreach ($cases as [$input, $error]) {
            $admin->post($form, $input, ['Referer' => "http://localhost{$form}"])->assertRedirect($form);
            $admin->get($form)->assertSee($error);
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_schedules'));

        for ($i = 1; $i <= ThreadSchedules::PER_THREAD; $i++) {
            $admin->post($form, ['action' => $i % 2 === 0 ? 'lock' : 'unlock', 'run_at' => $this->local($i * 3600)])->assertRedirect($form);
        }
        $admin->post($form, ['action' => 'lock', 'run_at' => $this->local(20 * 3600)], ['Referer' => "http://localhost{$form}"]);
        $admin->get($form)->assertSee('A thread can have 10 changes planned at once.');
        self::assertSame(ThreadSchedules::PER_THREAD, (int) $this->scalar('SELECT COUNT(*) FROM thread_schedules'));
    }

    public function testAPlannedMoveCanBeCancelledOrCarriedOut(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Moving soon');
        $admin = $this->adminClient();
        $form = "/threads/{$thread}/schedule";

        $admin->post($form, ['action' => 'move', 'run_at' => $this->local(3600), 'node_id' => (string) self::OFF_TOPIC]);
        $admin->get($form)->assertSee('Move thread')->assertSee('to Off-Topic');
        $id = (int) $this->scalar('SELECT id FROM thread_schedules');
        $admin->post("{$form}/{$id}/cancel")->assertRedirect($form);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_schedules'));
        $admin->post("{$form}/{$id}/cancel")->assertRedirect($form);
        $admin->get($form)->assertSee('This change was already made or cancelled.');
        self::assertSame(['thread_schedule', 'thread_unschedule'], static::$db->column("SELECT action FROM moderation_log WHERE action LIKE 'thread_%schedule' ORDER BY id"));

        $admin->post($form, ['action' => 'move', 'run_at' => $this->local(3600), 'node_id' => (string) self::OFF_TOPIC]);
        $this->clock->advance(Duration::fromSeconds(3600));
        self::assertSame(1, $this->app()->container->get(ThreadSchedules::class)->runDue());
        self::assertSame(self::OFF_TOPIC, (int) $this->thread($thread)['node_id']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'thread_moved' AND user_id = ?", [$this->userId('Mira')]));
    }

    public function testAModeratorWhoLostTheRightChangesNothing(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Left alone');
        $this->createMember('Moritz', 'Member-password-1', SystemGroup::Moderator->value);
        $moritz = $this->newClient();
        $moritz->login('Moritz', 'Member-password-1')->assertRedirect('/');
        $moritz->post("/threads/{$thread}/schedule", ['action' => 'lock', 'run_at' => $this->local(3600)])->assertRedirect();
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM thread_schedules'));

        // Moritz steps down before the time comes.
        static::$db->update('users', [
            'primary_group_id' => SystemGroup::Registered->value,
            'permission_combination_id' => $this->app()->container->get(PermissionService::class)->combinationIdFor([SystemGroup::Registered->value]),
        ], ['id' => $this->userId('Moritz')]);
        $this->clock->advance(Duration::fromSeconds(3600));
        self::assertSame(0, $this->app()->container->get(ThreadSchedules::class)->runDue());
        self::assertSame(0, (int) $this->thread($thread)['is_locked']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_schedules'), 'A change that cannot be made is dropped, not retried forever.');
    }

    public function testPlansEndWithTheThreadOrThePlannersAccount(): void
    {
        $mira = $this->memberClient('Mira');
        $this->createMember('Moritz', 'Member-password-1', SystemGroup::Moderator->value);
        $kept = $this->startThread($mira, 'Kept thread');
        $merged = $this->startThread($mira, 'Merged thread');
        $admin = $this->adminClient();
        $admin->post("/threads/{$merged}/schedule", ['action' => 'lock', 'run_at' => $this->local(3600)]);
        $admin->post("/threads/{$kept}/schedule", ['action' => 'lock', 'run_at' => $this->local(3600)]);
        $moritz = $this->newClient();
        $moritz->login('Moritz', 'Member-password-1')->assertRedirect('/');
        $moritz->post("/threads/{$kept}/schedule", ['action' => 'stick', 'run_at' => $this->local(7200)])->assertRedirect();

        $confirm = $admin->post('/mod/threads', ['ids' => [$kept, $merged], 'action' => 'merge'])->location();
        $admin->post($confirm, ['target' => (string) $kept])->assertRedirect("/threads/{$kept}/");
        self::assertSame([$kept, $kept], array_map(intval(...), static::$db->column('SELECT thread_id FROM thread_schedules ORDER BY id')));

        $this->app()->container->get(AccountEraser::class)->erase($this->user($this->userId('Moritz')));
        self::assertSame(['lock'], static::$db->column('SELECT action FROM thread_schedules'));

        $admin->post('/posts/' . (int) $this->thread($kept)['first_post_id'] . '/delete', ['hard' => '1'])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_schedules'));
    }

    /** A time from now as the admin's date and time field sends it, to the minute (the admin's zone is UTC). */
    private function local(int $offset): string
    {
        return gmdate('Y-m-d\TH:i', $this->clock->timestamp() + $offset);
    }

    private function threadPath(int $id): string
    {
        return "/threads/{$id}/" . Str::slug((string) $this->thread($id)['title']);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
