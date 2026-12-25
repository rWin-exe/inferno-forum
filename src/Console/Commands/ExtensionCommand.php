<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Extension\ExtensionException;
use Inferno\Extension\ExtensionManager;
use Inferno\Extension\ExtensionRegistry;
use Inferno\Extension\ExtensionStatus;
use Inferno\Extension\Manifest;
use Inferno\I18n\Translator;
use Override;

#[AsCommand(
    name: 'extension',
    description: 'List, install, update, enable, disable or uninstall extensions',
    usage: 'extension [list] | extension install|update|enable|disable|uninstall <vendor/name> [--yes]',
)]
final class ExtensionCommand extends Command
{
    private const array ACTIONS = ['install', 'update', 'enable', 'disable', 'uninstall'];

    public function __construct(
        private readonly ExtensionManager $manager,
        private readonly ExtensionRegistry $registry,
        private readonly Translator $translator,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        // Like the rest of the command line, in English.
        $this->translator->setLocale('en');
        $action = $input->argument(0) ?? 'list';
        if ($action === 'list') {
            return $this->list($output);
        }
        $id = (string) $input->argument(1);
        if (!in_array($action, self::ACTIONS, true) || !Manifest::isValidId($id)) {
            $output->error('Usage: bin/inferno extension install|update|enable|disable|uninstall <vendor/name>');
            return self::FAILURE;
        }
        if ($action === 'uninstall' && !$input->flag('yes')
            && strtolower($input->ask("Uninstalling {$id} deletes its tables and everything in them. Continue? (yes/no)", 'no')) !== 'yes') {
            $output->line('Nothing was changed.');
            return self::FAILURE;
        }

        try {
            match ($action) {
                'install' => $this->manager->install($id),
                'update' => $this->manager->update($id),
                'enable' => $this->manager->enable($id),
                'disable' => $this->manager->disable($id),
                'uninstall' => $this->manager->uninstall($id),
            };
        } catch (ExtensionException $e) {
            $output->error($e->problem->message($this->translator));
            return self::FAILURE;
        }
        $output->success(match ($action) {
            'install' => "{$id} is installed and turned on.",
            'update' => "{$id} is updated.",
            'enable' => "{$id} is turned on.",
            'disable' => "{$id} is turned off.",
            'uninstall' => "{$id} is uninstalled.",
        });
        return self::SUCCESS;
    }

    private function list(Output $output): int
    {
        if ($this->registry->isSafeMode()) {
            $output->warning('Safe mode is on (extensions.safe_mode): no extension runs.');
        }
        $statuses = $this->manager->list();
        if ($statuses === []) {
            $output->line('No extensions in ' . $this->registry->root() . '.');
            return self::SUCCESS;
        }
        $output->table(['Extension', 'Version', 'State', 'Note'], array_values(array_map(fn (ExtensionStatus $s): array => [
            $s->id,
            $s->installedVersion !== null && $s->manifest !== null && $s->manifest->version !== $s->installedVersion
                ? "{$s->installedVersion} → {$s->manifest->version}"
                : ($s->installedVersion ?? $s->manifest->version ?? ''),
            $s->state->value . ($s->isInstalled() && !$s->enabled && $s->state->value !== 'disabled' ? ' (off)' : ''),
            $s->problem?->message($this->translator) ?? '',
        ], $statuses)));
        return self::SUCCESS;
    }
}
