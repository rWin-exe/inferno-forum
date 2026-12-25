<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Event\CronRunning;
use Inferno\Event\EventDispatcher;
use Inferno\Kernel\Application;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\System\BackgroundTasks;
use Inferno\System\CronAddress;
use Inferno\System\RunBy;
use Inferno\System\SystemState;
use Inferno\System\TasksByVisits;
use Inferno\Tests\Support\BoardDirectory;
use Override;
use Time\Duration;

/**
 * The background tasks on boards without a command line: an address for the
 * scheduler of a hosting package, and visits where there is none either.
 */
final class TasksWithoutCronTest extends ForumTestCase
{
    private bool $fails = false;

    #[Override]
    protected static function config(): array
    {
        return ['app' => ['tasks_by_visits' => true]];
    }

    #[Override]
    protected function prepare(Application $app): Application
    {
        $app->container->get(EventDispatcher::class)->listen(CronRunning::class, function (CronRunning $event): void {
            $event->task('Sync the shop', fn (): int => $this->fails ? throw new \RuntimeException('The shop is closed.') : 3, 'acme/shop');
        }, owner: 'acme/shop');
        return $app;
    }

    public function testTheAddressRunsEveryTaskForWhoeverKnowsIt(): void
    {
        $address = $this->address();
        self::assertMatchesRegularExpression('~^/cron/[0-9a-f]{32}$~', $address);
        $guest = $this->newClient();
        $answer = $guest->get($address)->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8')->assertHeader('Cache-Control', 'no-store')->assertHeader('X-Robots-Tag', 'noindex');
        self::assertMatchesRegularExpression('/^' . count(BackgroundTasks::TASKS) . ' background tasks ran in [0-9.]+ s\.\n$/', $answer->body());
        $report = $this->tasks()->report();
        self::assertSame([], array_diff(array_keys(BackgroundTasks::TASKS), array_keys($report)));
        self::assertSame([3, RunBy::Address], [$report['extensions']['count'], $report['extensions']['by']]);
        // It counts as cron: the system page and the checklist are content.
        $admin = $this->adminClient();
        $admin->get('/admin/system')->assertOk()->assertSee('Last run')->assertDontSee('Run by visits');

        // Any other key leads nowhere, and does not say that there is one.
        $guest->get('/cron/' . str_repeat('0', 32))->assertStatus(404);
        $guest->get('/cron/visit')->assertStatus(404);

        $this->fails = true;
        $guest->get($address)->assertOk()->assertSee('1 of ' . count(BackgroundTasks::TASKS) . ' background tasks failed')->assertDontSee('The shop is closed.');
    }

    public function testTheAddressWorksWhileTheBoardIsClosed(): void
    {
        $this->app()->container->get(Settings::class)->save([Setting::BoardClosed->value => true]);
        $this->newClient()->get('/')->assertStatus(503);
        $this->newClient()->get($this->address())->assertOk()->assertSee('background tasks ran');
        $this->newClient()->post('/cron/visit', withToken: false)->assertStatus(204);
    }

    /** Only one run at a time, whoever starts it. */
    public function testABusyRunIsLeftAlone(): void
    {
        self::$db->insert('leases', ['name' => 'cron', 'holder' => 'another server', 'expires_at' => $this->clock->timestamp() + 60], null);
        $this->newClient()->get($this->address())->assertOk()->assertSee('Another run of the background tasks is busy');
        self::assertSame([], $this->tasks()->report());
    }

    public function testABrowserAsksForTheTasksOnceNothingHasRunThemForLong(): void
    {
        // The board is new: the first visit is told to ask, the next ones are not.
        $guest = $this->newClient();
        self::assertSame('/cron/visit', $this->offered($guest->get('/')->body()));
        self::assertNull($this->offered($guest->get('/')->body()));
        $guest->post('/cron/visit', withToken: false)->assertStatus(204);
        $report = $this->tasks()->report();
        self::assertSame(RunBy::Visit, $report['extensions']['by']);
        $ran = $report['extensions']['at'];

        // Soon after there is nothing to do, whoever asks.
        $this->clock->advance(Duration::fromSeconds(600));
        self::assertNull($this->offered($guest->get('/')->body()));
        $guest->post('/cron/visit', withToken: false)->assertStatus(204);
        self::assertSame($ran, $this->tasks()->report()['extensions']['at']);

        // After 20 minutes without a run there is.
        $this->clock->advance(Duration::fromSeconds(601));
        self::assertSame('/cron/visit', $this->offered($guest->get('/')->body()));
        $guest->post('/cron/visit', withToken: false)->assertStatus(204);
        self::assertSame($ran + 1201, $this->tasks()->report()['extensions']['at']);

        // The system page says that visits do it, and how to have it done regularly.
        $page = $this->adminClient()->get('/admin/system')->assertOk()->assertSee('Run by visits')->assertSee('by a visit');
        $page->assertSee('id="cron-address">' . BoardDirectory::url() . $this->address() . '</code>')->assertSee('bin/inferno');
    }

    public function testVisitsKeepOutOfItWhereCronRuns(): void
    {
        $this->app()->container->get(SystemState::class)->set(SystemState::CRON_FINISHED_AT, (string) ($this->clock->timestamp() - 900));
        self::assertNull($this->offered($this->newClient()->get('/')->body()));
        self::assertFalse($this->app()->container->get(TasksByVisits::class)->areDue());
    }

    /** A run that has to stop early goes on, the next time, with what it did not get to. */
    public function testTasksThatWaitedLongestComeFirst(): void
    {
        $report = $this->app()->container->get(SystemState::class);
        $entry = static fn (int $at): array => ['count' => 0, 'ms' => 0, 'failed' => false, 'error' => '', 'at' => $at, 'by' => 'visit'];
        $now = $this->clock->timestamp();
        // Everything had its turn an hour ago, but for two: "tags" never, "drafts" two hours ago.
        $known = array_fill_keys(array_diff(array_keys(BackgroundTasks::TASKS), ['tags']), $entry($now - 3600));
        $known['drafts'] = $entry($now - 7200);
        $report->set(BackgroundTasks::REPORT, json_encode($known, JSON_THROW_ON_ERROR));
        $results = $this->tasks()->run(by: RunBy::Visit);
        self::assertNotNull($results);
        self::assertSame(['tags', 'drafts', 'digests', 'missed_mail'], array_slice(array_keys($results), 0, 4));
    }

    private function address(): string
    {
        return BoardDirectory::strip(substr($this->app()->container->get(CronAddress::class)->url(), strlen('http://localhost')));
    }

    private function tasks(): BackgroundTasks
    {
        return $this->app()->container->get(BackgroundTasks::class);
    }

    /** What the page's scripts are told to ask for. */
    private function offered(string $page): ?string
    {
        self::assertSame(1, preg_match('~<script[^>]* id="inferno-config"[^>]*>(.*?)</script>~s', $page, $m));
        return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR)['routes']['tasks'] ?? null;
    }
}
