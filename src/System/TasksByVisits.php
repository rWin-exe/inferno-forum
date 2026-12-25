<?php

declare(strict_types=1);

namespace Inferno\System;

use Inferno\Cache\Cache;
use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Container;
use Inferno\Support\TimeLimit;
use Time\Duration;

/**
 * Keeps the background tasks going on boards without cron, as many hosting
 * packages have none: a visit finds that they are due and runs them once its
 * page was sent. Where PHP cannot go on working after it answered, the
 * visitor's browser asks for the run instead (CronController::afterVisit()).
 *
 * This is a stand-in: on a quiet board nothing runs until somebody comes by.
 * As soon as cron does its work, no visit finds anything due.
 */
final readonly class TasksByVisits
{
    /** Without a run for this long they are due: longer than cron is advised to pause. */
    private const int AFTER_SECONDS = 1200;
    /** Visits look at most this often. */
    private const int LOOK_SECONDS = 60;
    private const string LOOKED = 'cron.visits_looked';

    public function __construct(
        private Cache $cache,
        private SystemState $state,
        private Clock $clock,
        private Container $container,
        #[FromConfig('app.tasks_by_visits')] private bool $enabled = true,
    ) {
    }

    /** Whether this visit is to run the tasks; asks the database once a minute at most. */
    public function isUpToThisVisit(): bool
    {
        if (!$this->enabled || $this->cache->get(self::LOOKED) !== null) {
            return false;
        }
        $this->cache->set(self::LOOKED, $this->clock->timestamp(), Duration::fromSeconds(self::LOOK_SECONDS));
        return $this->areDue();
    }

    public function areDue(): bool
    {
        return $this->enabled && $this->clock->timestamp() - $this->lastRun() >= self::AFTER_SECONDS;
    }

    /** Runs what is due, for as long as a web server lets a request go on; one run at a time. */
    public function run(): void
    {
        TimeLimit::extend(120);
        $this->container->get(BackgroundTasks::class)->run(by: RunBy::Visit);
    }

    /** Whether PHP can go on after the visitor has got the whole page. */
    public static function canFollowTheAnswer(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    private function lastRun(): int
    {
        $runs = $this->state->values(SystemState::CRON_FINISHED_AT, SystemState::VISIT_FINISHED_AT);
        return max([0, ...array_map(intval(...), array_values($runs))]);
    }
}
