<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Install\SchemaState;
use Inferno\Queue\JobQueue;
use Inferno\Queue\JobRunner;
use Override;

/**
 * Works off queued jobs as they arrive. Optional: without it, jobs run
 * after the response that queued them and from cron. Run it under a
 * process manager; it stops by itself after --max-seconds so that code
 * updates take effect, and finishes the current job on SIGTERM.
 */
#[AsCommand(name: 'queue:work', description: 'Run queued jobs (e-mail and more) as they arrive; --once to stop when the queue is empty')]
final class QueueWorkCommand extends Command
{
    private bool $stopping = false;

    public function __construct(
        private readonly JobRunner $runner,
        private readonly JobQueue $queue,
        private readonly SchemaState $schema,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        if (!$this->schema->isCurrent()) {
            $output->error('The database needs an update first: run bin/inferno upgrade, or open the board in a browser.');
            return self::FAILURE;
        }
        $once = $input->flag('once');
        $sleep = max(1, (int) ($input->option('sleep') ?? '3'));
        $deadline = time() + max(1, (int) ($input->option('max-seconds') ?? '3600'));
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, function (): void {
                    $this->stopping = true;
                });
            }
        }

        $total = 0;
        while (!$this->stopping && time() < $deadline) {
            $ran = $this->runner->run(maxJobs: 50, maxSeconds: 30.0);
            $total += $ran;
            if ($ran === 0) {
                if ($once) {
                    break;
                }
                sleep($sleep);
            }
        }
        $stats = $this->queue->stats();
        $output->success(sprintf('%d jobs run; %d waiting, %d failed.', $total, $stats['pending'], $stats['failed']));
        return 0;
    }
}
