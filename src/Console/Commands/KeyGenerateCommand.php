<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Security\Keyring;
use Override;

#[AsCommand(name: 'key:generate', description: 'Print a new random application key for config/local.php')]
final class KeyGenerateCommand extends Command
{
    #[Override]
    public function run(Input $input, Output $output): int
    {
        $output->line(Keyring::generate());
        $output->warning('Changing the key signs everyone out and invalidates stored two-factor secrets.');
        return self::SUCCESS;
    }
}
