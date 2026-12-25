<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Routing\Router;
use Override;

#[AsCommand(name: 'routes', description: 'List all HTTP routes')]
final class RoutesCommand extends Command
{
    public function __construct(private readonly Router $router)
    {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        $output->table(['Name', 'Path', 'Handler'], array_map(
            static fn (array $r): array => [$r['name'] ?? '', $r['path'], str_replace('Inferno\\Http\\Controller\\', '', $r['handler'])],
            $this->router->describe(),
        ));
        return self::SUCCESS;
    }
}
