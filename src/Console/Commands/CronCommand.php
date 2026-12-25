<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Install\SchemaState;
use Inferno\System\BackgroundTasks;
use Override;

#[AsCommand(name: 'cron', description: 'Run periodic maintenance (schedule every 5–15 minutes)')]
final class CronCommand extends Command
{
    public function __construct(
        private readonly BackgroundTasks $tasks,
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
        $failed = 0;
        $results = $this->tasks->run(progress: static function (string $label, int $count, ?string $error) use ($output, &$failed): void {
            if ($error === null) {
                $output->line(sprintf('  %-26s %d', $label, $count));
            } else {
                $failed++;
                $output->error("  {$label}: {$error}");
            }
        });
        if ($results === null) {
            // Started by hand on the system page, or the previous cron is still busy: it does the work.
            $output->line('Another run of the background tasks is busy; nothing to do.');
            return self::SUCCESS;
        }
        if ($failed > 0) {
            $output->error("{$failed} task(s) failed; the log has the details.");
            return self::FAILURE;
        }
        $output->success('Maintenance complete.');
        return self::SUCCESS;
    }
}
