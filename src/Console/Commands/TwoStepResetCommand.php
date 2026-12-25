<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Auth\Authenticator;
use Inferno\Auth\TwoFactorService;
use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Support\Logger;
use Inferno\User\UserRepository;
use Override;

/**
 * Turns two-step verification off for one member, from the server: for an
 * administrator who lost both the authenticator app and the recovery codes
 * and so cannot sign in to reset it in the Admin control panel.
 */
#[AsCommand(
    name: 'user:reset-two-step',
    description: 'Turn two-step verification off for a member who lost their authenticator and recovery codes',
    usage: 'user:reset-two-step <username> [--yes]',
)]
final class TwoStepResetCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly TwoFactorService $twoFactor,
        private readonly Authenticator $auth,
        private readonly Logger $logger,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        $name = (string) $input->argument(0);
        if ($name === '') {
            $output->error('Usage: bin/inferno user:reset-two-step <username>');
            return self::FAILURE;
        }
        $user = $this->users->findByUsername($name);
        if ($user === null) {
            $output->error("No member is called \"{$name}\".");
            return self::FAILURE;
        }
        if (!$user->hasTwoFactor) {
            $output->info("{$user->username} does not use two-step verification; nothing to do.");
            return self::SUCCESS;
        }
        if (!$input->flag('yes') && $input->isInteractive()
            && !in_array(strtolower($input->ask("Turn two-step verification off for {$user->username}? [y/N]", 'n')), ['y', 'yes'], true)) {
            $output->line('Nothing changed.');
            return self::SUCCESS;
        }
        $this->twoFactor->disable($user);
        // Whoever had the account until now is signed out, wherever they were.
        $this->auth->logoutEverywhere($user->id);
        $this->logger->info("Two-step verification turned off from the command line for member {$user->id}; signed out everywhere.");
        $output->success("Two-step verification is off for {$user->username}, who was signed out everywhere. They can set it up again on their account's security page.");
        return self::SUCCESS;
    }
}
