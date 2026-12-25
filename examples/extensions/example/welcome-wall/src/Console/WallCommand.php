<?php

declare(strict_types=1);

namespace Example\WelcomeWall\Console;

use Example\WelcomeWall\Wall;
use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;

#[AsCommand(name: 'welcome-wall', description: 'Show who is on the welcome wall (example extension)')]
final class WallCommand extends Command
{
    public function __construct(private readonly Wall $wall)
    {
    }

    public function run(Input $input, Output $output): int
    {
        $output->title('Welcome wall: ' . $this->wall->count() . ' member(s)');
        $output->table(['Member', 'Joined'], array_map(
            static fn (array $entry): array => [$entry['member']->username, gmdate('Y-m-d H:i', $entry['joined_at']) . ' UTC'],
            $this->wall->latest(20),
        ));
        return self::SUCCESS;
    }
}
