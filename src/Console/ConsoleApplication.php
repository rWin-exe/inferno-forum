<?php

declare(strict_types=1);

namespace Inferno\Console;

use Inferno\Extension\ExtensionRegistry;
use Inferno\Kernel\Application;
use ReflectionClass;
use Throwable;

/**
 * `bin/inferno <command> [arguments] [--options]`
 */
final class ConsoleApplication
{
    public function __construct(private readonly Application $app)
    {
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv, Output $output = new Output()): int
    {
        $name = $argv[1] ?? 'list';
        try {
            // Extensions can add commands; one that fails to start is left out (and logged).
            $this->app->bootExtensions();
        } catch (Throwable $e) {
            $output->warning('Extensions could not be started: ' . $e->getMessage());
        }
        $commands = $this->commands();

        if ($name === 'list' || $name === '--help' || $name === 'help') {
            $output->title('Inferno Forum ' . Application::VERSION . ' (PHP ' . PHP_VERSION . ')');
            $output->table(['Command', 'Description'], array_map(
                static fn (AsCommand $meta): array => [$meta->name, $meta->description],
                array_column($commands, 'meta'),
            ));
            return Command::SUCCESS;
        }

        $entry = $commands[$name] ?? null;
        if ($entry === null) {
            $output->error("Unknown command \"{$name}\". Run `bin/inferno list`.");
            return Command::FAILURE;
        }

        try {
            $command = $this->app->container->get($entry['class']);
            return $command->run(new Input(array_slice($argv, 2)), $output);
        } catch (Throwable $e) {
            $output->error($e->getMessage());
            if (!$this->app->environment->isProduction()) {
                $output->line($e->getTraceAsString());
            }
            return Command::FAILURE;
        } finally {
            // What a command left for later (the alerts and webhooks of a
            // thread the background tasks published) runs before it ends,
            // as it does after a web request.
            $this->app->terminate();
        }
    }

    /**
     * The board's commands, then those of extensions that run (which cannot
     * take a name the board's commands have).
     *
     * @return array<string, array{class: class-string<Command>, meta: AsCommand}>
     */
    private function commands(): array
    {
        $classes = [];
        foreach (glob(__DIR__ . '/Commands/*Command.php') ?: [] as $file) {
            $classes[] = __NAMESPACE__ . '\\Commands\\' . basename($file, '.php');
        }
        if ($this->app->container->resolved(ExtensionRegistry::class)) {
            $classes = [...$classes, ...array_values($this->app->container->get(ExtensionRegistry::class)->commands())];
        }
        $commands = [];
        foreach ($classes as $class) {
            if (!is_subclass_of($class, Command::class)) {
                continue;
            }
            $meta = (new ReflectionClass($class))->getAttributes(AsCommand::class)[0] ?? null;
            if ($meta !== null) {
                $instance = $meta->newInstance();
                $commands[$instance->name] ??= ['class' => $class, 'meta' => $instance];
            }
        }
        ksort($commands);
        return $commands;
    }
}
