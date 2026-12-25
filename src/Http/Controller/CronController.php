<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Http\Controller;
use Inferno\Http\Response;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Support\TimeLimit;
use Inferno\System\BackgroundTasks;
use Inferno\System\CronAddress;
use Inferno\System\RunBy;
use Inferno\System\TasksByVisits;

/**
 * The background tasks on boards without a command line: an address for the
 * scheduler of a hosting package, and what a visitor's browser asks for where
 * PHP cannot work on after its answer (TasksByVisits).
 */
final class CronController extends Controller
{
    public function __construct(
        private readonly BackgroundTasks $tasks,
        private readonly CronAddress $address,
        private readonly TasksByVisits $visits,
    ) {
    }

    /** Runs every task and says in plain words how that went; schedulers show or mail it. */
    #[Get('/cron/{key}', name: 'cron')]
    public function run(string $key): Response
    {
        if (!$this->address->matches($key)) {
            $this->notFound();
        }
        TimeLimit::extend(300);
        $started = hrtime(true);
        $results = $this->tasks->run(by: RunBy::Address);
        $seconds = max(0.1, round((hrtime(true) - $started) / 1e9, 1));
        $failed = array_keys(array_filter($results ?? [], static fn (array $result): bool => $result['failed']));
        return $this->plain(match (true) {
            $results === null => 'Another run of the background tasks is busy; nothing to do.',
            $failed !== [] => count($failed) . ' of ' . count($results) . " background tasks failed in {$seconds} s; the system page of the Admin control panel says why.",
            default => count($results) . " background tasks ran in {$seconds} s.",
        });
    }

    /** Needs no token: it does nothing unless the tasks are due, and then only what cron would. */
    #[Post('/cron/visit', name: 'cron.visit', csrf: false)]
    public function afterVisit(): Response
    {
        if ($this->visits->areDue()) {
            $this->visits->run();
        }
        return new Response('', 204);
    }

    private function plain(string $text): Response
    {
        return new Response($text . "\n", 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
