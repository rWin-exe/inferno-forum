<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

/**
 * The Admin control panel dashboard: the posts chart covers the last 14
 * calendar days, and a day the statistics task did not record is shown as
 * missing rather than as a quiet day.
 */
final class AdminDashboardTest extends ForumTestCase
{
    public function testTheChartCoversTheLastFourteenDays(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin')->assertOk()->assertDontSee('Posts in the last 14 days');

        $now = $this->clock->timestamp();
        $day = static fn (int $daysAgo): int => (int) gmdate('Ymd', $now - $daysAgo * 86400);
        static::$db->insertMany('stats_daily', [
            ['stat_date' => $day(0), 'posts' => 4],
            ['stat_date' => $day(3), 'posts' => 2],
            ['stat_date' => $day(5), 'posts' => 0],
            ['stat_date' => $day(20), 'posts' => 9],
        ]);

        $page = $admin->get('/admin')->assertOk()->assertSee('Posts in the last 14 days');
        $page->assertSee('title="Jan 15, 2027: 4 posts"')->assertSee('title="Jan 12, 2027: 2 posts"')->assertSee('title="Jan 10, 2027: 0 posts"');
        $page->assertSee('title="Jan 14, 2027: no statistics recorded"')->assertSee('title="Jan 2, 2027: no statistics recorded"');
        $page->assertDontSee('Jan 1, 2027')->assertDontSee('Dec 26, 2026');
        self::assertSame(14, substr_count($page->body(), 'class="bar-chart__col'));
        self::assertSame(11, substr_count($page->body(), 'class="bar-chart__col is-empty"'));
        // The busiest day is the full height; the others are scaled to it.
        $page->assertSee('bar-h-10')->assertSee('bar-h-5')->assertSee('bar-h-0');
    }

    public function testTheApprovalCountsSayWhatWaits(): void
    {
        $this->adminClient()->get('/admin')->assertOk()->assertSee('Posts to approve')->assertSee('Members to approve');
    }
}
