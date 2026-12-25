<?php

declare(strict_types=1);

namespace Inferno\Extension;

use Closure;
use Inferno\Console\AsCommand;
use Inferno\Console\Command;
use Inferno\Event\CronRunning;
use Inferno\Event\EventDispatcher;
use Inferno\View\Hooks;
use InvalidArgumentException;
use ReflectionClass;

/**
 * What an extension can tell the board while it starts (Extension::boot()):
 * the events it listens to, the template hooks it fills, the commands it
 * adds. Nothing takes effect unless boot() finishes: an extension that fails
 * on the way leaves nothing half registered.
 */
final class ExtensionContext
{
    /** @var list<array{0: class-string, 1: Closure|array{0: class-string, 1: string}|class-string, 2: int}> */
    private array $listeners = [];
    /** @var list<array{0: string, 1: string|Closure(array<string, mixed>): mixed, 2: Closure|array{0: class-string, 1: string}|null}> */
    private array $hooks = [];
    /** @var list<class-string<Command>> */
    private array $commands = [];

    public function __construct(
        public readonly Manifest $manifest,
        private readonly ExtensionAssets $assets,
    ) {
    }

    public function id(): string
    {
        return $this->manifest->id;
    }

    /** A path inside the extension's directory. */
    public function path(string $relative = ''): string
    {
        return $this->manifest->path($relative);
    }

    /**
     * @param class-string $event one of the board's events (Inferno\Event\…)
     * @param Closure|array{0: class-string, 1: string}|class-string $listener a closure, [Class::class, 'method']
     *        or an invokable class, built by the container when the event happens
     */
    public function listen(string $event, Closure|array|string $listener, int $priority = 0): void
    {
        if (!class_exists($event)) {
            throw new InvalidArgumentException("There is no event {$event}.");
        }
        $this->listeners[] = [$event, $listener, $priority];
    }

    /**
     * @param string|Closure(array<string, mixed>): mixed $handler one of the extension's views ("badge" for
     *        views/badge.html), or a closure given the hook's data that returns text (escaped) or SafeHtml
     * @param Closure|array{0: class-string, 1: string}|null $data for a view: a closure or [Class::class, 'method']
     *        (built by the container) given the hook's data, returning more variables for the view; called only
     *        when the hook is rendered, so the page pays for what it shows
     */
    public function hook(string $hook, string|Closure $handler, Closure|array|null $data = null): void
    {
        if (!in_array($hook, Hooks::NAMES, true)) {
            throw new InvalidArgumentException("The board has no template hook \"{$hook}\".");
        }
        if (is_string($handler) && !str_contains($handler, '::')) {
            $handler = $this->id() . '::' . $handler;
        }
        $this->hooks[] = [$hook, $handler, $data];
    }

    /**
     * @param class-string<Command> $class a command with #[AsCommand], run as `bin/inferno <name>`
     */
    public function command(string $class): void
    {
        if (!is_subclass_of($class, Command::class) || new ReflectionClass($class)->getAttributes(AsCommand::class) === []) {
            throw new InvalidArgumentException("{$class} is not a command with #[AsCommand].");
        }
        $this->commands[] = $class;
    }

    /**
     * A task for `bin/inferno cron`, run after the board's own. It returns
     * how many things it handled.
     *
     * @param Closure(): int|array{0: class-string, 1: string} $task a closure, or [Class::class, 'method'],
     *        built by the container only when cron runs
     */
    public function cron(string $label, Closure|array $task): void
    {
        $id = $this->id();
        $this->listen(CronRunning::class, static function (CronRunning $cron) use ($label, $task, $id): void {
            $cron->task($label, $task, $id);
        });
    }

    /** The URL of a file in the extension's public/ directory ("css/wall.css"). */
    public function asset(string $path): string
    {
        return $this->assets->url($this->id(), $path);
    }

    /**
     * Registers what boot() asked for. Called by the board once boot() has
     * returned.
     *
     * @internal
     * @return list<class-string<Command>> the commands it adds
     */
    public function commit(EventDispatcher $events, Hooks $hooks): array
    {
        foreach ($this->listeners as [$event, $listener, $priority]) {
            $events->listen($event, $listener, $priority, $this->id());
        }
        foreach ($this->hooks as [$hook, $handler, $data]) {
            $hooks->add($hook, $handler, $this->id(), $data);
        }
        $commands = $this->commands;
        $this->listeners = $this->hooks = $this->commands = [];
        return $commands;
    }
}
