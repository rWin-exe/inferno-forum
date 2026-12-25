<?php

declare(strict_types=1);

namespace Inferno\Extension;

use Closure;
use Inferno\Console\Command;
use Inferno\Event\EventDispatcher;
use Inferno\Kernel\Container;
use Inferno\Support\Logger;
use Inferno\View\Hooks;
use LogicException;
use Throwable;

/**
 * The extensions that run on this request, in two steps.
 *
 * Loading reads which extensions are turned on and their extension.json, and
 * makes their classes loadable; templates, phrases and routes are found from
 * that. None of an extension's code runs for it. An extension whose files
 * are newer than its installed version, or that needs another version of
 * the board, PHP or another extension, does not run until that is resolved.
 *
 * Booting then builds each extension's class and runs its boot(). One that
 * fails there is logged and left out (its listeners, hooks and commands), so
 * a broken extension cannot take the board down; the Admin control panel
 * shows why.
 */
final class ExtensionRegistry
{
    /** @var array<string, Manifest>|null */
    private ?array $loaded = null;
    /** @var array<string, ExtensionProblem> id => why it does not run */
    private array $problems = [];
    /** @var array<string, ExtensionProblem> id => why its boot() failed */
    private array $failures = [];
    /** @var array<string, class-string<Command>> command name => class */
    private array $commands = [];
    /** @var array<string, string> namespace => src directory, of every extension made loadable in this process */
    private static array $autoload = [];
    private static bool $autoloaderRegistered = false;
    private bool $booted = false;

    /**
     * @param Closure(): array<string, string> $enabled the extensions turned on (id => installed version);
     *        may throw while the board is not installed or its database is out of date
     */
    public function __construct(
        private readonly string $root,
        private readonly Closure $enabled,
        private readonly Container $container,
        private readonly Logger $logger,
        private readonly bool $safeMode = false,
    ) {
    }

    /** The directory extensions live in (extensions/ unless configured). */
    public function root(): string
    {
        return $this->root;
    }

    public function directory(string $id): string
    {
        return $this->root . '/' . $id;
    }

    public function isSafeMode(): bool
    {
        return $this->safeMode;
    }

    /**
     * @return array<string, Manifest> id => manifest, of the extensions that run
     */
    public function loaded(): array
    {
        if ($this->loaded !== null) {
            return $this->loaded;
        }
        $this->loaded = [];
        if ($this->safeMode) {
            return [];
        }
        try {
            $enabled = ($this->enabled)();
        } catch (Throwable) {
            // Not installed yet, or the database is behind the code: no extensions until it is not.
            return [];
        }

        $candidates = [];
        foreach ($enabled as $id => $version) {
            $id = (string) $id;
            try {
                $manifest = Manifest::load($this->directory($id), $id);
            } catch (InvalidManifest $e) {
                $this->problems[$id] = self::manifestProblem($e, $this->directory($id));
                continue;
            }
            if ($manifest->version !== $version) {
                $this->problems[$id] = self::versionProblem($manifest->version, (string) $version);
            } elseif (($problem = $manifest->incompatibility()) !== null) {
                $this->problems[$id] = $problem;
            } else {
                $candidates[$id] = $manifest;
            }
        }
        // Extensions that need others run only with them, in a version they accept.
        do {
            $removed = false;
            foreach ($candidates as $id => $manifest) {
                foreach ($manifest->requiredExtensions() as $other => $constraint) {
                    if (!isset($candidates[$other]) || !VersionConstraint::satisfies($candidates[$other]->version, $constraint)) {
                        $this->problems[$id] = new ExtensionProblem('needs_extension', ['id' => $other, 'constraint' => $constraint]);
                        unset($candidates[$id]);
                        $removed = true;
                        continue 2;
                    }
                }
            }
        } while ($removed);

        foreach ($candidates as $id => $manifest) {
            $this->makeLoadable($manifest);
        }
        return $this->loaded = $candidates;
    }

    /**
     * Runs the boot() of every loaded extension, once per request.
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;
        $loaded = $this->loaded();
        if ($loaded === []) {
            return;
        }
        $events = $this->container->get(EventDispatcher::class);
        $hooks = $this->container->get(Hooks::class);
        $assets = $this->container->get(ExtensionAssets::class);
        foreach ($loaded as $id => $manifest) {
            $context = new ExtensionContext($manifest, $assets);
            try {
                foreach ($manifest->hooks as $hook => $view) {
                    $context->hook($hook, $view);
                }
                $this->instance($manifest)?->boot($context);
                foreach ($context->commit($events, $hooks) as $class) {
                    $this->commands[self::commandName($class)] = $class;
                }
            } catch (Throwable $e) {
                $this->failures[$id] = new ExtensionProblem('failed', ['error' => $e->getMessage()]);
                $this->logger->error("The extension {$id} failed to start: {$e->getMessage()}", ['exception' => $e]);
            }
        }
    }

    /**
     * The extension's class, built by the container (null if it has none).
     * Its classes must be loadable (see makeLoadable()).
     */
    public function instance(Manifest $manifest): ?Extension
    {
        if ($manifest->class === '') {
            return null;
        }
        if (!class_exists($manifest->class)) {
            throw new LogicException("{$manifest->class} cannot be found in src/.");
        }
        $extension = $this->container->get($manifest->class);
        if (!$extension instanceof Extension) {
            throw new LogicException("{$manifest->class} must extend " . Extension::class . '.');
        }
        return $extension;
    }

    /**
     * Lets PHP find the extension's classes: "Acme\Hello\Wall\Entry" in
     * src/Wall/Entry.php (PSR-4).
     */
    public function makeLoadable(Manifest $manifest): void
    {
        if ($manifest->namespace === '') {
            return;
        }
        self::$autoload[$manifest->namespace] = $manifest->path('src');
        if (!self::$autoloaderRegistered) {
            // One autoloader for the whole process, however many applications it boots (workers, tests).
            self::$autoloaderRegistered = true;
            spl_autoload_register(static function (string $class): void {
                foreach (self::$autoload as $namespace => $directory) {
                    if (str_starts_with($class, $namespace)) {
                        $file = $directory . '/' . str_replace('\\', '/', substr($class, strlen($namespace))) . '.php';
                        if (is_file($file)) {
                            require_once $file;
                            return;
                        }
                    }
                }
            });
        }
    }

    /**
     * @return array<string, ExtensionProblem> id => why it does not run, for extensions that are turned on
     */
    public function problems(): array
    {
        $this->loaded();
        return $this->problems;
    }

    /**
     * @return array<string, ExtensionProblem> id => the error its boot() ended with
     */
    public function failures(): array
    {
        return $this->failures;
    }

    /**
     * @return array<string, class-string<Command>> command name => class, of the extensions that started
     */
    public function commands(): array
    {
        return $this->commands;
    }

    /**
     * A short fingerprint of the extensions that run and their versions, for
     * the names of cached routes and phrases: they change with it, so every
     * server picks the right ones without clearing anything. Empty without
     * extensions.
     */
    public function cacheKey(): string
    {
        $loaded = $this->loaded();
        if ($loaded === []) {
            return '';
        }
        return substr(hash('xxh128', implode(',', array_map(static fn (Manifest $m): string => $m->id . '@' . $m->version, $loaded))), 0, 12);
    }

    /**
     * @return array<string, array{0: string, 1: string}> id => [views directory, version], of those that have views
     */
    public function viewDirectories(): array
    {
        $directories = [];
        foreach ($this->loaded() as $id => $manifest) {
            if (is_dir($manifest->path('views'))) {
                $directories[$id] = [$manifest->path('views'), $manifest->version];
            }
        }
        return $directories;
    }

    /**
     * @return array<string, string> id => lang directory, of those that have phrases
     */
    public function languageDirectories(): array
    {
        $directories = [];
        foreach ($this->loaded() as $id => $manifest) {
            if (is_dir($manifest->path('lang'))) {
                $directories[$id] = $manifest->path('lang');
            }
        }
        return $directories;
    }

    /**
     * @return array<string, array{0: string, 1: string}> id => [src directory, namespace], where controllers are found
     */
    public function controllerSources(): array
    {
        $sources = [];
        foreach ($this->loaded() as $id => $manifest) {
            if ($manifest->namespace !== '' && is_dir($manifest->path('src'))) {
                $sources[$id] = [$manifest->path('src'), $manifest->namespace];
            }
        }
        return $sources;
    }

    /** Why an extension.json cannot be used: its files are gone, or it says something wrong. */
    public static function manifestProblem(InvalidManifest $e, string $directory): ExtensionProblem
    {
        return $e->missing
            ? new ExtensionProblem('missing', ['path' => $directory])
            : new ExtensionProblem('invalid', ['details' => implode(' ', $e->problems)]);
    }

    /** Files of another version than the installed one: an update to run, or files older than what ran. */
    public static function versionProblem(string $files, string $installed): ExtensionProblem
    {
        return new ExtensionProblem(VersionConstraint::compare($files, $installed) < 0 ? 'older_files' : 'update', ['files' => $files, 'installed' => $installed]);
    }

    /** @param class-string<Command> $class */
    private static function commandName(string $class): string
    {
        $attribute = new \ReflectionClass($class)->getAttributes(\Inferno\Console\AsCommand::class)[0] ?? null;
        return $attribute?->newInstance()->name ?? throw new LogicException("{$class} has no #[AsCommand].");
    }
}
