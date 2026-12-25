<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Console\Commands\CronCommand;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Event\CronRunning;
use Inferno\Event\EventDispatcher;
use Inferno\Kernel\Application;
use Inferno\Kernel\Paths;
use Inferno\Mail\MailException;
use Inferno\Mail\Message;
use Inferno\Mail\Transport;
use Inferno\System\BackgroundTasks;
use Inferno\System\RunBy;
use Override;

/**
 * The system page runs background tasks on request and sends a test
 * e-mail, both for full administrators only, both rate limited and logged.
 */
final class BackgroundTasksTest extends ForumTestCase
{
    private bool $mailFails = false;
    private bool $taskFails = false;

    #[Override]
    protected function prepare(Application $app): Application
    {
        if ($this->mailFails) {
            $app->container->instance(Transport::class, new class implements Transport {
                #[Override]
                public function send(Message $message): void
                {
                    throw new MailException('Could not connect to mail.example.test:587 (Connection refused)');
                }
            });
        }
        if ($this->taskFails) {
            $app->container->get(EventDispatcher::class)->listen(CronRunning::class, static function (CronRunning $event): void {
                $event->task('Sync the shop', static fn (): int => throw new \RuntimeException("The shop server\n  answered 503."), 'acme/shop');
            }, owner: 'acme/shop');
        }
        return $app;
    }

    public function testAFailingTaskIsShownWithItsErrorUntilItRunsCleanly(): void
    {
        $this->taskFails = true;
        $admin = $this->adminClient();
        [$code] = $this->cron();
        self::assertSame(1, $code);
        $report = $this->app()->container->get(BackgroundTasks::class)->report();
        self::assertTrue($report['extensions']['failed']);
        self::assertSame('Sync the shop (acme/shop): The shop server answered 503.', $report['extensions']['error']);
        self::assertSame('', $report['trophies']['error']);
        self::assertSame(['extensions'], $this->app()->container->get(BackgroundTasks::class)->failing());

        // On the dashboard as a warning, and on the system page with its error.
        $admin->get('/admin')->assertOk()->assertSee('your attention');
        $admin->get('/admin/system')->assertOk()->assertSee('This task failed the last time it ran: Tasks of extensions')
            ->assertSee('Sync the shop (acme/shop): The shop server answered 503.');

        // Running cleanly again clears it.
        $this->taskFails = false;
        [$code] = $this->cron();
        self::assertSame(0, $code);
        self::assertSame([], $this->app()->container->get(BackgroundTasks::class)->failing());
        $admin->get('/admin/system')->assertOk()->assertDontSee('failed the last time it ran');
    }

    public function testTheStatusTestsTheStoreAndNamesTheLargestTables(): void
    {
        $page = $this->adminClient()->get('/admin/system')->assertOk()->assertSee('Largest tables');
        $page->assertDontSee('The test file could not be stored');
        self::assertSame('', $this->cache->get('system.storage_test'), 'Written, read back and removed.');
        self::assertSame([], glob($this->app()->container->get(\Inferno\Kernel\Paths::class)->storage('attachments/status-check-*')) ?: []);
    }

    public function testAnAdministratorRunsOneTaskNow(): void
    {
        $admin = $this->adminClient();
        $page = $admin->get('/admin/system')->assertOk()->assertSee('Background tasks')->assertSee('Group promotions')->assertSee('Not yet');
        self::assertSame(count(BackgroundTasks::TASKS), substr_count($page->body(), 'name="task" value="') - 1, 'One button per task, and one for all.');

        $admin->post('/admin/system/tasks', ['task' => 'trophies'])->assertRedirect('/admin/system#tasks');
        $admin->get('/admin/system')->assertOk()->assertSee('Trophies: done, nothing to do in')->assertSee('by hand');

        $report = $this->app()->container->get(BackgroundTasks::class)->report();
        self::assertSame(['trophies'], array_keys($report));
        self::assertSame(RunBy::Hand, $report['trophies']['by']);
        self::assertSame($this->clock->timestamp(), $report['trophies']['at']);
        self::assertSame('{"tasks":"trophies"}', $this->scalar("SELECT details FROM admin_log WHERE action = 'cron_run'"));
        self::assertNull($this->scalar("SELECT value FROM system_state WHERE name = 'cron.finished_at'"), 'Cron itself has still never run.');
    }

    public function testRunningEverythingByHandLeavesCronsOwnRecordAlone(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/system/tasks', ['task' => 'all'])->assertRedirect('/admin/system#tasks');
        $admin->get('/admin/system')->assertOk()->assertSee(count(BackgroundTasks::TASKS) . ' tasks done')->assertSee('Has never run');
        self::assertNull($this->scalar("SELECT value FROM system_state WHERE name = 'cron.finished_at'"));
        $admin->get('/admin/log')->assertOk()->assertSee('Ran background tasks')->assertSee('Tasks: All tasks');

        [$code] = $this->cron();
        self::assertSame(0, $code);
        self::assertSame((string) $this->clock->timestamp(), $this->scalar("SELECT value FROM system_state WHERE name = 'cron.finished_at'"));
        $report = $this->app()->container->get(BackgroundTasks::class)->report();
        self::assertSame(array_keys(BackgroundTasks::TASKS), array_keys($report));
        self::assertSame(RunBy::Cron, $report['statistics']['by']);
        self::assertSame(3, $report['statistics']['count']);
    }

    public function testOnlyOneRunAtATime(): void
    {
        $lock = fopen($this->app()->container->get(Paths::class)->storage('cron.lock'), 'c');
        self::assertNotFalse($lock);
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $admin = $this->adminClient();
            $admin->post('/admin/system/tasks', ['task' => 'all'])->assertRedirect('/admin/system#tasks');
            $admin->get('/admin/system')->assertOk()->assertSee('The background tasks are already running');
            [$code, $printed] = $this->cron();
            self::assertSame(0, $code);
            self::assertStringContainsString('Another run of the background tasks is busy', $printed);
            self::assertSame([], $this->app()->container->get(BackgroundTasks::class)->report());
            self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'cron_run'"));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->adminClient()->post('/admin/system/tasks', ['task' => 'sessions'])->assertRedirect();
        self::assertSame(['sessions'], array_keys($this->app()->container->get(BackgroundTasks::class)->report()));
    }

    public function testARunOnAnotherServerIsWaitedFor(): void
    {
        static::$db->insert('leases', ['name' => 'cron', 'holder' => 'elsewhere', 'expires_at' => $this->clock->timestamp() + 600], idColumn: null);
        [$code, $printed] = $this->cron();
        self::assertSame(0, $code);
        self::assertStringContainsString('Another run of the background tasks is busy', $printed);
        self::assertSame([], $this->app()->container->get(BackgroundTasks::class)->report());

        // A server that died frees it by running out.
        $this->clock->advance(\Time\Duration::fromSeconds(601));
        [$code] = $this->cron();
        self::assertSame(0, $code);
        self::assertNotSame([], $this->app()->container->get(BackgroundTasks::class)->report());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM leases'), 'Given back after the run.');
    }

    public function testOnlyFullAdministratorsUseTheSystemPage(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/system/tasks', ['task' => 'everything'])->assertStatus(404);
        $admin->post('/admin/system/tasks', ['task' => 'trophies'], withToken: false)->assertStatus(419);

        $member = $this->memberClient('Mira');
        $member->post('/admin/system/tasks', ['task' => 'all'])->assertStatus(403);
        $member->post('/admin/system/test-mail')->assertStatus(403);
        self::assertSame([], $this->app()->container->get(BackgroundTasks::class)->report());
        self::assertCount(0, $this->mail->messages);
    }

    public function testRunsAreRateLimited(): void
    {
        $admin = $this->adminClient();
        for ($i = 0; $i < 10; $i++) {
            $admin->post('/admin/system/tasks', ['task' => 'rate_limits'])->assertRedirect();
        }
        $admin->post('/admin/system/tasks', ['task' => 'rate_limits'])->assertStatus(429)->assertSee('Please try again in 10 minutes.');
    }

    public function testTheTestEmailGoesToTheAdministratorsOwnAddress(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/system')->assertOk()->assertSee('Test e-mail')->assertSee('admin@example.test');

        $admin->post('/admin/system/test-mail')->assertRedirect('/admin/system#mail');
        $admin->get('/admin/system')->assertSee('The test e-mail has been sent to admin@example.test.');

        $message = $this->mail->last();
        self::assertNotNull($message);
        self::assertSame('admin@example.test', $message->to);
        self::assertSame('Test e-mail from Test Board', $message->subject);
        self::assertStringContainsString('If you can read it, the board can send e-mail.', $message->text);
        self::assertSame('{"sent":true}', $this->scalar("SELECT details FROM admin_log WHERE action = 'mail_test'"));

        for ($i = 0; $i < 4; $i++) {
            $admin->post('/admin/system/test-mail')->assertRedirect();
        }
        $admin->post('/admin/system/test-mail')->assertStatus(429);
        self::assertCount(5, $this->mail->messages);
    }

    public function testAFailingMailSetupShowsItsError(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/system/test-mail')->assertRedirect('/admin/system#mail');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM system_state WHERE name = 'mail.accepted_at'"));
        $this->mailFails = true;
        $admin->post('/admin/system/test-mail')->assertRedirect('/admin/system#mail');
        $admin->get('/admin/system')->assertOk()->assertSee('The test e-mail could not be sent: Could not connect to mail.example.test:587 (Connection refused)');
        self::assertSame('{"sent":false}', $this->scalar("SELECT details FROM admin_log WHERE action = 'mail_test' ORDER BY id DESC LIMIT 1"));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM system_state WHERE name = 'mail.accepted_at'"), 'The last test decides whether e-mail works.');
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function cron(): array
    {
        $output = fopen('php://memory', 'w+');
        self::assertNotFalse($output);
        $code = $this->app()->container->get(CronCommand::class)->run(new Input([], false), new Output($output));
        rewind($output);
        return [$code, (string) stream_get_contents($output)];
    }
}
