<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Install\SchemaState;
use Inferno\Install\ServerToken;
use Inferno\Kernel\Container;
use Inferno\Kernel\Paths;
use Override;

/**
 * The installer and the update page in the browser ask for a token from the
 * server's storage directory. This shows it to whoever can run commands on the
 * server, which is easier than finding the file, and in a container the only way.
 */
#[AsCommand(name: 'setup:token', description: 'Show the token that the installer or the update page asks for in the browser')]
final class SetupTokenCommand extends Command
{
    public function __construct(
        private readonly Paths $paths,
        private readonly ServerToken $token,
        private readonly Container $container,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        if (!is_file($this->paths->localConfig)) {
            return $this->show(ServerToken::INSTALL, 'Install token', 'Open the board in a browser and enter it in the installer.', $output);
        }
        try {
            // Built only now: before the installation there is no database to ask.
            $current = $this->container->get(SchemaState::class)->isCurrent();
        } catch (\Throwable $e) {
            $output->error('The database cannot be reached: ' . $e->getMessage());
            return self::FAILURE;
        }
        if ($current) {
            $output->line('The board is installed and up to date: no token is needed.');
            return self::SUCCESS;
        }
        return $this->show(ServerToken::UPGRADE, 'Update token', 'Open the board in a browser and enter it on the update page, or run bin/inferno upgrade instead.', $output);
    }

    private function show(string $file, string $label, string $next, Output $output): int
    {
        $token = $this->token->get($file);
        if ($token === null) {
            $output->error("The token could not be written to {$file}: this user cannot write to the storage directory.");
            return self::FAILURE;
        }
        $output->line("{$label}: {$token}");
        $output->line($next);
        return self::SUCCESS;
    }
}
