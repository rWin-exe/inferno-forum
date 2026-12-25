<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\View\Engine;
use Override;

#[AsCommand(name: 'views:warm', description: 'Precompile all templates (deployment step)')]
final class ViewsWarmCommand extends Command
{
    public function __construct(private readonly Engine $view)
    {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        $output->success($this->view->warm() . ' templates compiled.');
        return self::SUCCESS;
    }
}
