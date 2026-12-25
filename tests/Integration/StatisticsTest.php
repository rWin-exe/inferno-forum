<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Statistics\DailyStatistics;
use Inferno\Statistics\Measure;
use Inferno\Statistics\Period;
use Inferno\Statistics\Series;
use Inferno\Statistics\StatisticsRange;
use Inferno\Statistics\StatisticsReport;
use Time\Duration;

/** Counting what each day brought, and the charts made of it. */
final class StatisticsTest extends ForumTestCase
{
    /** 15 January 2027, 08:00 UTC: when the tests' clock starts. */
    private const int TODAY = 20_833;

    public function testCountsTheLastDaysAgainButNotWhoWasActive(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $post = $this->reply($mira, $thread, 'A reply');
        $this->record();
        $day = Period::date(self::TODAY);
        self::assertSame(['posts' => 2, 'threads' => 1], $this->day($day, 'posts', 'threads'));
        $active = $this->day($day, 'active_members')['active_members'];
        self::assertGreaterThanOrEqual(1, $active);

        // The next day: a post of yesterday goes, and yesterday is counted again.
        $this->clock->advance(Duration::fromSeconds(86_400));
        static::$db->update('posts', ['state' => 'deleted'], ['id' => $post]);
        static::$db->execute('UPDATE users SET last_activity_at = ?', [$this->clock->timestamp()]);
        $this->record();
        self::assertSame(['posts' => 1, 'active_members' => $active], $this->day($day, 'posts', 'active_members'), 'Who was active yesterday stays as it was.');
        self::assertSame(0, $this->day(Period::date(self::TODAY + 1), 'posts')['posts']);

        // Days further back stay as they were.
        $this->clock->advance(Duration::fromSeconds(5 * 86_400));
        static::$db->execute("UPDATE posts SET state = 'deleted'");
        $this->record();
        self::assertSame(1, $this->day($day, 'posts')['posts']);
        static::$db->execute("UPDATE posts SET state = 'visible'"); // for the counters checked after each test
        self::assertNull($this->row('SELECT 1 FROM stats_daily WHERE stat_date = ?', [Period::date(self::TODAY + 2)]), 'Cron did not run then.');
    }

    public function testFillsTheDaysBeforeTheBoardCounted(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'));
        static::$db->execute('DELETE FROM stats_daily');
        static::$db->delete('system_state', ['name' => 'statistics.filled']);
        $old = self::TODAY - 400;
        static::$db->execute('UPDATE users SET created_at = ?', [$old * 86_400]);
        static::$db->update('threads', ['created_at' => ($old + 2) * 86_400 + 5], ['id' => $thread]);
        // Counted by the board already, whatever the tables say now.
        static::$db->insert('stats_daily', ['stat_date' => Period::date($old + 1), 'posts' => 7], idColumn: null);

        $this->record();
        self::assertSame(2, $this->day(Period::date($old), 'registrations')['registrations']);
        self::assertSame(7, $this->day(Period::date($old + 1), 'posts')['posts']);
        self::assertSame(['threads' => 1, 'posts' => 0], $this->day(Period::date($old + 2), 'threads', 'posts'));
        self::assertSame(401, (int) $this->scalar('SELECT COUNT(*) FROM stats_daily'), 'Every day has a record, quiet ones as well.');

        // Once only, unless older content comes in.
        static::$db->delete('stats_daily', ['stat_date' => Period::date($old)]);
        $this->record();
        self::assertNull($this->row('SELECT 1 FROM stats_daily WHERE stat_date = ?', [Period::date($old)]));
        DailyStatistics::forget(static::$db);
        $this->record();
        self::assertNotNull($this->row('SELECT 1 FROM stats_daily WHERE stat_date = ?', [Period::date($old)]));
    }

    public function testComparesWithTheTimeBefore(): void
    {
        $this->history(self::TODAY - 60, 30, posts: 4, active: 2);
        $this->history(self::TODAY - 30, 30, posts: 6, active: 3);
        $this->history(self::TODAY, 1, posts: 100, active: 100);
        [$posts, $active, $report] = $this->report(StatisticsRange::Month);
        self::assertCount(30, $report['periods']);
        self::assertSame([self::TODAY - 30, self::TODAY - 1], [$report['from'], $report['to']], 'Today is not over yet.');
        self::assertSame(180.0, $posts->total);
        self::assertEqualsWithDelta(0.5, $posts->change, 0.0001);
        self::assertSame([3.0, 6], [$active->total, $posts->top], 'Members are averaged over the days.');

        [$posts, , $report] = $this->report(StatisticsRange::Quarter);
        self::assertCount(13, $report['periods']);
        self::assertSame(42.0, $posts->values[12]);
        self::assertNull($posts->values[0], 'Before the first record.');
        self::assertNull($posts->change, 'The weeks before were not counted.');
    }

    public function testMonthsAndYearsFollowTheCalendar(): void
    {
        $this->history(self::TODAY - 800, 800, posts: 1, active: 1);
        [$posts, , $report] = $this->report(StatisticsRange::Year);
        self::assertCount(12, $report['periods']);
        self::assertSame(['Feb 2026', 'Jan 2027'], [$report['periods'][0]->name, $report['periods'][11]->name]);
        self::assertSame([28.0, 14.0], [$posts->values[0], $posts->values[11]], 'January up to yesterday.');
        self::assertTrue($report['periods'][11]->isRunning);
        self::assertEqualsWithDelta(0.0, $posts->change, 0.0001, 'The same days a year earlier.');

        [$posts, , $report] = $this->report(StatisticsRange::All);
        self::assertSame(['2024', '2025', '2026', '2027'], array_column($report['periods'], 'name'));
        self::assertSame(365.0, $posts->values[1]);
        self::assertSame(800.0, $posts->total);
        self::assertNull($posts->change);

        // A young board by month.
        static::$db->execute('DELETE FROM stats_daily WHERE stat_date < ?', [Period::date(self::TODAY - 40)]);
        [, , $report] = $this->report(StatisticsRange::All);
        self::assertSame(['Dec 2026', 'Jan 2027'], array_column($report['periods'], 'name'));
    }

    public function testScalesAreRound(): void
    {
        $tops = [];
        foreach ([0, 1, 2, 3, 5, 7, 11, 20, 41, 99, 100, 101, 5999, 6001] as $most) {
            $tops[$most] = new Series(Measure::Posts, [(float) $most, null], 0.0, null)->top;
        }
        self::assertSame([0 => 2, 1 => 2, 2 => 2, 3 => 4, 5 => 6, 7 => 10, 11 => 20, 20 => 20, 41 => 60, 99 => 100, 100 => 200, 101 => 200, 5999 => 6000, 6001 => 10000], $tops);
        $series = new Series(Measure::Posts, [null, 3.0, 4.0, 0.0], 7.0, null);
        self::assertSame(['75%', 2], [$series->height(3.0), $series->peak()]);
        self::assertNull(new Series(Measure::Posts, [null, 0.0], 0.0, null)->peak());
    }

    public function testEveryAdministratorSeesThePage(): void
    {
        $admin = $this->adminClient();
        static::$db->execute('DELETE FROM stats_daily');
        $admin->get('/admin/statistics')->assertOk()->assertSee('Nothing has been counted yet');

        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Counted');
        $this->reply($mira, $thread, 'A reply');
        $this->clock->advance(Duration::fromSeconds(86_400));
        $this->record();
        $this->history(self::TODAY - 60, 59, posts: 1, active: 1);
        $admin = $this->adminClient(); // a day later the first session has ended
        $page = $admin->get('/admin/statistics')->assertOk()
            ->assertSee('Busiest forums')->assertSee('General Discussion')->assertSee('Most active members')->assertSee('Mira')
            ->assertSee('data-chart-name="Jan 15, 2027" data-chart-value="2"')
            ->assertSee('Posts from Dec 17, 2026 to Jan 15, 2027: 30. The most: 2 (Jan 15, 2027).')
            ->assertSee('height="100%"');
        self::assertSame(5, substr_count($page->body(), 'class="card chart-card"'));
        foreach (['13w', '12m', 'all', 'nonsense'] as $range) {
            $admin->get("/admin/statistics?range={$range}")->assertOk()->assertSee('Active members');
        }
        $admin->get('/admin/statistics?range=12m')->assertSee('Jan 2027, so far');

        $csv = $admin->get('/admin/statistics/export')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=utf-8');
        self::assertStringStartsWith("date,active_members,registrations,posts,threads,reactions\r\n2026-11-16,1,0,1,0,0\r\n", $csv->body());

        $jonas = $this->memberClient('Jonas');
        $jonas->get('/admin/statistics')->assertStatus(403);
        $jonas->get('/admin/statistics/export')->assertStatus(403);
    }

    /** Somebody who reads the statistics learns of no forum they may not see. */
    public function testLeavesOutForumsTheAdministratorMayNotSee(): void
    {
        $this->startThread($this->adminClient(), 'Secret plans');
        $activity = $this->app()->container->get(StatisticsReport::class)->activity(self::TODAY, self::TODAY);
        self::assertContains(self::GENERAL, array_column($activity['forums'], 'id'));
        static::$db->update('nodes', ['title' => 'Hidden place'], ['id' => self::GENERAL]);
        $this->clock->advance(Duration::fromSeconds(86_400));
        $this->record();
        $admin = $this->adminClient();
        $admin->get('/admin/statistics')->assertSee('Hidden place');
        static::$db->upsert('permission_entries', ['group_id' => 2, 'node_id' => self::GENERAL, 'permission' => 'forum.view', 'value' => 3], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(\Inferno\Permission\PermissionService::class)->rebuildAll();
        $admin->get('/admin/statistics')->assertOk()->assertDontSee('Hidden place');
    }

    private function record(): void
    {
        $this->app()->container->get(DailyStatistics::class)->record();
    }

    private function history(int $first, int $days, int $posts, int $active): void
    {
        for ($day = $first; $day < $first + $days; $day++) {
            static::$db->upsert('stats_daily', ['stat_date' => Period::date($day), 'posts' => $posts, 'active_members' => $active], ['stat_date']);
        }
    }

    /** @return array{Series, Series, array{periods: non-empty-list<Period>, series: list<Series>, from: int, to: int, since: ?int}} posts, active members and the report */
    private function report(StatisticsRange $range): array
    {
        $report = $this->app()->container->get(StatisticsReport::class)->build($range);
        $series = [];
        foreach ($report['series'] as $one) {
            $series[$one->measure->value] = $one;
        }
        return [$series['posts'], $series['active_members'], $report];
    }

    /** @return array<string, int> */
    private function day(int $date, string ...$columns): array
    {
        $row = $this->row('SELECT ' . implode(', ', $columns) . ' FROM stats_daily WHERE stat_date = ?', [$date]);
        self::assertNotNull($row, "No record for {$date}");
        return array_map(intval(...), $row);
    }
}
