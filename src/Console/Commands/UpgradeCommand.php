<?php

declare(strict_types=1);

namespace Inferno\Console\Commands;

use Inferno\Cache\Cache;
use Inferno\Cache\CacheDirectory;
use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Migrator;
use Inferno\Extension\ExtensionException;
use Inferno\Extension\ExtensionManager;
use Inferno\I18n\Translator;
use Inferno\Install\SchemaState;
use Inferno\Install\ServerToken;
use Inferno\Kernel\Application;
use Inferno\Kernel\Container;
use Inferno\System\Leases;
use Inferno\View\Engine;
use Override;

#[AsCommand(
    name: 'upgrade',
    description: 'After deploying new files: apply database changes and renew compiled caches',
    usage: 'upgrade [--if-needed]',
)]
final class UpgradeCommand extends Command
{
    /** Shared with the update in the browser: servers starting at once update one after the other. */
    public const string LEASE = 'upgrade';
    private const int LEASE_SECONDS = 900;

    public function __construct(
        private readonly Migrator $migrator,
        private readonly CacheDirectory $directory,
        private readonly Cache $cache,
        private readonly Engine $view,
        private readonly ServerToken $token,
        private readonly Container $container,
        private readonly SchemaState $schema,
        private readonly Leases $leases,
    ) {
    }

    #[Override]
    public function run(Input $input, Output $output): int
    {
        if ($this->schema->isEmpty()) {
            $output->error('This database holds no board that could be updated. Install one with bin/inferno install, or restore a backup with bin/inferno restore.');
            return self::FAILURE;
        }
        // --if-needed (the container image at every start): nothing to do when nothing waits.
        // Asked of the database itself: the answer pages get is remembered for a few minutes.
        if ($input->flag('if-needed') && $this->schema->pending() === [] && $this->container->get(ExtensionManager::class)->pendingUpdates() === []) {
            $output->line('Inferno Forum ' . Application::VERSION . ' is up to date.');
            return self::SUCCESS;
        }
        $lease = $this->leases->acquire(self::LEASE, self::LEASE_SECONDS);
        if ($lease === null) {
            $output->warning('Another server is updating the board right now; nothing to do here.');
            return self::SUCCESS;
        }
        try {
            return $this->upgrade($output);
        } finally {
            $this->leases->release(self::LEASE, $lease);
        }
    }

    private function upgrade(Output $output): int
    {
        $output->title('Updating Inferno Forum ' . Application::VERSION);
        $applied = $this->migrator->migrate(static fn (string $name) => $output->info('  → ' . $name));
        $output->success($applied === [] ? 'The database was already up to date.' : count($applied) . ' database change(s) applied.');
        $this->updateExtensions($output);

        $this->cache->clear();
        $this->directory->clear();
        $output->success($this->view->warm() . ' templates compiled.');
        // A token for the browser update is of no use any more.
        $this->token->delete(ServerToken::UPGRADE);
        $output->line('  If OPcache does not check files for changes (validate_timestamps=0), reload PHP-FPM now.');
        return self::SUCCESS;
    }

    /**
     * Extensions whose files were replaced with a newer version do not run
     * until their update has: it runs here, after the board's own changes.
     */
    private function updateExtensions(Output $output): void
    {
        // Built only now: before the board's database was updated, there may be no extensions table.
        $manager = $this->container->get(ExtensionManager::class);
        $translator = $this->container->get(Translator::class);
        $translator->setLocale('en');
        foreach ($manager->pendingUpdates() as $status) {
            try {
                $manifest = $manager->update($status->id);
                $output->success("Extension {$status->id} updated to {$manifest->version}.");
            } catch (ExtensionException $e) {
                $output->warning("Extension {$status->id} was not updated: " . $e->problem->message($translator));
            }
        }
    }
}
