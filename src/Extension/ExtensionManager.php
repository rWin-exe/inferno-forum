<?php

declare(strict_types=1);

namespace Inferno\Extension;

use Inferno\Cache\GuestPageVersion;
use Inferno\Routing\RouteCache;
use Inferno\Routing\Router;
use Inferno\Support\Logger;
use Inferno\Support\Value;
use Throwable;

/**
 * Installs, updates, turns on and off and uninstalls extensions, for the
 * Admin control panel and `bin/inferno extension`. Extensions are put on the
 * server as files (extensions/<vendor>/<name>/); nothing here uploads or
 * downloads code.
 *
 * Every step checks first and refuses with a reason (ExtensionException),
 * so an extension is never left half installed by a request that should
 * not have run: one that needs another extension, or that another needs,
 * or whose pages would clash with the board's.
 */
final readonly class ExtensionManager
{
    public function __construct(
        private ExtensionRegistry $registry,
        private ExtensionStore $store,
        private ExtensionMigrator $migrator,
        private ExtensionAssets $assets,
        private RouteCache $routes,
        private Router $router,
        private GuestPageVersion $guestPages,
        private Logger $logger,
    ) {
    }

    /**
     * Every extension in the extensions directory and every installed one,
     * by name.
     *
     * @return array<string, ExtensionStatus>
     */
    public function list(): array
    {
        $installed = $this->store->all();
        $statuses = [];
        foreach (array_unique([...$this->discover(), ...array_keys($installed)]) as $id) {
            $statuses[$id] = $this->status($id, $installed);
        }
        uasort($statuses, static fn (ExtensionStatus $a, ExtensionStatus $b): int => [mb_strtolower($a->name()), $a->id] <=> [mb_strtolower($b->name()), $b->id]);
        return $statuses;
    }

    /**
     * @param array<string, array{version: string, enabled: bool, installed_at: int, updated_at: int}>|null $installed
     */
    public function status(string $id, ?array $installed = null): ExtensionStatus
    {
        $installed ??= $this->store->all();
        $record = $installed[$id] ?? null;
        if (!Manifest::isValidId($id)) {
            return new ExtensionStatus($id, ExtensionState::Invalid, null, $record['version'] ?? null, $record['enabled'] ?? false, new ExtensionProblem('directory'));
        }
        try {
            $manifest = Manifest::load($this->registry->directory($id), $id);
        } catch (InvalidManifest $e) {
            $problem = ExtensionRegistry::manifestProblem($e, $this->registry->directory($id));
            if ($record === null) {
                return new ExtensionStatus($id, ExtensionState::Invalid, null, null, false, $problem);
            }
            return new ExtensionStatus($id, $e->missing ? ExtensionState::Missing : ExtensionState::Invalid, null, $record['version'], $record['enabled'], $problem);
        }

        if ($record === null) {
            $problem = $manifest->incompatibility() ?? $this->missingRequirement($manifest, $installed);
            return new ExtensionStatus($id, $problem === null ? ExtensionState::Available : ExtensionState::Incompatible, $manifest, null, false, $problem);
        }
        if ($manifest->version !== $record['version']) {
            $problem = ExtensionRegistry::versionProblem($manifest->version, $record['version']);
            if ($problem->key === 'update') {
                // The new files must suit this board before their update can run.
                $problem = $manifest->incompatibility() ?? $this->missingRequirement($manifest, $installed) ?? $problem;
            }
            return new ExtensionStatus($id, ExtensionState::UpdatePending, $manifest, $record['version'], $record['enabled'], $problem);
        }
        $problem = $manifest->incompatibility() ?? $this->missingRequirement($manifest, $installed);
        if (!$record['enabled']) {
            return new ExtensionStatus($id, ExtensionState::Disabled, $manifest, $record['version'], false, $problem);
        }
        if ($problem === null && !$this->registry->isSafeMode()) {
            $skipped = $this->router->skippedExtensions()[$id] ?? null;
            $problem = $this->registry->failures()[$id] ?? ($skipped !== null ? new ExtensionProblem('routes', ['error' => $skipped]) : null);
        }
        return new ExtensionStatus($id, ExtensionState::Enabled, $manifest, $record['version'], true, $problem);
    }

    /**
     * Installed extensions whose files are a newer version: their updates
     * have to run before they do again.
     *
     * @return list<ExtensionStatus>
     */
    public function pendingUpdates(): array
    {
        return array_values(array_filter($this->list(), static fn (ExtensionStatus $s): bool => $s->state === ExtensionState::UpdatePending));
    }

    /**
     * Runs its migrations and install(), and turns it on.
     *
     * @throws ExtensionException
     */
    public function install(string $id): Manifest
    {
        $status = $this->status($id);
        if ($status->isInstalled()) {
            throw ExtensionException::because('already_installed');
        }
        if (!$status->canInstall() || $status->manifest === null) {
            throw new ExtensionException($status->problem ?? new ExtensionProblem('directory'));
        }
        $manifest = $status->manifest;
        $this->registry->makeLoadable($manifest);
        $this->assertRoutesFit($manifest);
        try {
            $this->migrator->migrate($manifest);
            $this->registry->instance($manifest)?->install($this->context($manifest));
            $this->store->add($id, $manifest->version, enabled: true);
        } catch (Throwable $e) {
            // Leave nothing behind, so it can be installed again once fixed.
            try {
                $this->migrator->rollback($manifest);
            } catch (Throwable $undo) {
                $this->logger->error("Undoing the migrations of {$id} after its installation failed did not work either: {$undo->getMessage()}", ['exception' => $undo]);
            }
            throw ExtensionException::because('install_failed', ['error' => $e->getMessage()], $e);
        }
        $this->changed();
        return $manifest;
    }

    /**
     * Runs the migrations its new files bring and update(), and records the
     * new version: it runs again.
     *
     * @throws ExtensionException
     */
    public function update(string $id): Manifest
    {
        $status = $this->status($id);
        if (!$status->isInstalled()) {
            throw ExtensionException::because('not_installed');
        }
        if (!$status->canUpdate() || $status->manifest === null || $status->installedVersion === null) {
            throw new ExtensionException($status->state === ExtensionState::UpdatePending && $status->problem !== null ? $status->problem : new ExtensionProblem('no_update'));
        }
        $manifest = $status->manifest;
        $this->registry->makeLoadable($manifest);
        if ($status->enabled) {
            $this->assertRoutesFit($manifest);
        }
        try {
            $this->migrator->migrate($manifest);
            $this->registry->instance($manifest)?->update($this->context($manifest), $status->installedVersion);
            $this->store->setVersion($id, $manifest->version);
        } catch (Throwable $e) {
            // The migrations that ran stay: running the update again continues with the rest.
            throw ExtensionException::because('update_failed', ['error' => $e->getMessage()], $e);
        }
        $this->changed();
        return $manifest;
    }

    /** @throws ExtensionException */
    public function enable(string $id): void
    {
        $status = $this->status($id);
        if (!$status->isInstalled()) {
            throw ExtensionException::because('not_installed');
        }
        if ($status->enabled) {
            throw ExtensionException::because('already_enabled');
        }
        if (!$status->canEnable() || $status->manifest === null) {
            throw new ExtensionException($status->problem ?? new ExtensionProblem('no_update'));
        }
        $this->registry->makeLoadable($status->manifest);
        $this->assertRoutesFit($status->manifest);
        $this->store->setEnabled($id, true);
        $this->changed();
    }

    /** @throws ExtensionException */
    public function disable(string $id): void
    {
        $status = $this->status($id);
        if (!$status->isInstalled()) {
            throw ExtensionException::because('not_installed');
        }
        if (!$status->enabled) {
            throw ExtensionException::because('already_disabled');
        }
        if (($dependents = $this->dependents($id, enabledOnly: true)) !== []) {
            throw ExtensionException::because('needed_by_enabled', ['ids' => implode(', ', $dependents)]);
        }
        $this->store->setEnabled($id, false);
        $this->changed();
    }

    /**
     * Runs its uninstall() and undoes its migrations, the newest first: its
     * tables and their data are gone. When its files are missing or broken,
     * only the records of it are removed; its tables stay.
     *
     * @throws ExtensionException
     */
    public function uninstall(string $id): void
    {
        $status = $this->status($id);
        if (!$status->isInstalled()) {
            throw ExtensionException::because('not_installed');
        }
        if (($dependents = $this->dependents($id, enabledOnly: false)) !== []) {
            throw ExtensionException::because('needed_by_installed', ['ids' => implode(', ', $dependents)]);
        }
        $manifest = $status->manifest;
        if ($manifest !== null) {
            $this->registry->makeLoadable($manifest);
            try {
                $this->registry->instance($manifest)?->uninstall($this->context($manifest));
                $this->migrator->rollback($manifest);
            } catch (Throwable $e) {
                throw ExtensionException::because('uninstall_failed', ['error' => $e->getMessage()], $e);
            }
        } else {
            $this->migrator->forget($id);
        }
        $this->store->remove($id);
        $this->changed();
    }

    /**
     * The extensions in the extensions directory (vendor/name/extension.json),
     * also those whose directories are named wrongly, so they can be shown.
     *
     * @return list<string>
     */
    private function discover(): array
    {
        $root = $this->registry->root();
        $ids = [];
        foreach (glob($root . '/*/*/' . Manifest::FILE, GLOB_NOSORT) ?: [] as $file) {
            $ids[] = basename(dirname($file, 2)) . '/' . basename(dirname($file));
        }
        sort($ids);
        return $ids;
    }

    /**
     * The first extension it needs that is not installed and turned on in a
     * version it accepts.
     *
     * @param array<string, array{version: string, enabled: bool, installed_at: int, updated_at: int}> $installed
     */
    private function missingRequirement(Manifest $manifest, array $installed): ?ExtensionProblem
    {
        foreach ($manifest->requiredExtensions() as $other => $constraint) {
            $record = $installed[$other] ?? null;
            if ($record === null || !$record['enabled'] || !VersionConstraint::satisfies($record['version'], $constraint)) {
                return new ExtensionProblem('needs_extension', ['id' => $other, 'constraint' => $constraint]);
            }
        }
        return null;
    }

    /**
     * The installed extensions (or those turned on) that need this one.
     *
     * @return list<string>
     */
    private function dependents(string $id, bool $enabledOnly): array
    {
        $dependents = [];
        foreach ($this->store->all() as $other => $record) {
            if ($other === $id || ($enabledOnly && !$record['enabled'])) {
                continue;
            }
            try {
                $manifest = Manifest::load($this->registry->directory($other), $other);
            } catch (InvalidManifest) {
                continue;
            }
            if (isset($manifest->requiredExtensions()[$id])) {
                $dependents[] = $other;
            }
        }
        return $dependents;
    }

    /**
     * Its pages must not take addresses or route names the board or another
     * extension that runs already has.
     *
     * @throws ExtensionException
     */
    private function assertRoutesFit(Manifest $manifest): void
    {
        if ($manifest->namespace === '' || !is_dir($manifest->path('src'))) {
            return;
        }
        $sources = $this->registry->controllerSources();
        unset($sources[$manifest->id]);
        $sources[$manifest->id] = [$manifest->path('src'), $manifest->namespace];
        $skipped = Value::stringMap($this->routes->withExtensions($sources)->compile()['skipped'] ?? null);
        if (isset($skipped[$manifest->id])) {
            throw ExtensionException::because('routes', ['error' => $skipped[$manifest->id]]);
        }
    }

    private function context(Manifest $manifest): ExtensionContext
    {
        return new ExtensionContext($manifest, $this->assets);
    }

    /** Pages for guests may hold what extensions add, and every server has to see the change. */
    private function changed(): void
    {
        $this->store->forget();
        $this->guestPages->invalidate();
    }
}
