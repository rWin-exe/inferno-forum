<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Migrator;
use Override;

#[AsCommand(name: 'migrate', description: 'Apply pending database migrations (use --status to list them)')]
final class MigrateCommand extends Command
{
    public function __construct(private readonly Migrator $migrator)
    {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        if ($input->flag('status')) {
            $output->table(['Migration', 'Applied'], array_map(
                static fn (string $name, bool $applied): array => [$name, $applied ? 'yes' : 'pending'],
                array_keys($this->migrator->status()),
                $this->migrator->status(),
            ));
            return self::SUCCESS;
        }
        $applied = $this->migrator->migrate(static fn (string $name) => $output->info('  → ' . $name));
        $output->success($applied === [] ? 'Nothing to migrate.' : count($applied) . ' migration(s) applied.');
        return self::SUCCESS;
    }
}
