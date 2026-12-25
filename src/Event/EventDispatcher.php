<?php

declare(strict_types=1);

namespace Inferno\Event;

use Closure;
use Inferno\Kernel\Container;
use Inferno\Support\Logger;
use InvalidArgumentException;
use Throwable;

/**
 * Tells listeners what happened on the board (a thread was started, a member
 * joined) or what is about to happen (a post is submitted). Extensions listen
 * here; their listeners are built by the container only when an event they
 * listen to happens, so listening costs nothing on other requests.
 *
 * The board has already done what an event reports when it is dispatched, so
 * a listener that fails cannot undo it: in production the failure is logged
 * and the remaining listeners still run. In development and tests it is
 * thrown, so the extension's author sees it.
 */
final class EventDispatcher
{
    /** @var array<class-string, list<array{owner: string, listener: Closure|array{0: class-string, 1: string}|class-string, priority: int, order: int}>> */
    private array $listeners = [];
    /** @var array<class-string, list<array{owner: string, listener: Closure|array{0: class-string, 1: string}|class-string, priority: int, order: int}>> */
    private array $sorted = [];
    private int $order = 0;

    public function __construct(
        private readonly Container $container,
        private readonly Logger $logger,
        private readonly bool $rethrow,
    ) {
    }

    /**
     * @param class-string $event
     * @param Closure|array{0: class-string, 1: string}|class-string $listener a closure, [Class::class, 'method']
     *        or an invokable class; classes are built by the container when the event happens
     * @param int $priority listeners with a higher priority run first; equal ones in the order they were added
     * @param string $owner who added it ("core" or an extension's id), named when it fails
     */
    public function listen(string $event, Closure|array|string $listener, int $priority = 0, string $owner = 'core'): void
    {
        $this->listeners[$event][] = ['owner' => $owner, 'listener' => $listener, 'priority' => $priority, 'order' => $this->order++];
        unset($this->sorted[$event]);
    }

    /** @param class-string $event */
    public function hasListeners(string $event): bool
    {
        return ($this->listeners[$event] ?? []) !== [];
    }

    /**
     * @template T of object
     * @param T $event
     * @return T the event, as the listeners left it
     */
    public function dispatch(object $event): object
    {
        foreach ($this->listenersOf($event::class) as $entry) {
            try {
                $this->callable($entry['listener'])($event);
            } catch (Throwable $e) {
                if ($this->rethrow) {
                    throw $e;
                }
                $this->logger->error("A listener of {$entry['owner']} failed on " . $event::class . ': ' . $e->getMessage(), ['exception' => $e]);
            }
        }
        return $event;
    }

    /**
     * @param class-string $event
     * @return list<array{owner: string, listener: Closure|array{0: class-string, 1: string}|class-string, priority: int, order: int}>
     */
    private function listenersOf(string $event): array
    {
        if (!isset($this->sorted[$event])) {
            $listeners = $this->listeners[$event] ?? [];
            usort($listeners, static fn (array $a, array $b): int => [$b['priority'], $a['order']] <=> [$a['priority'], $b['order']]);
            $this->sorted[$event] = $listeners;
        }
        return $this->sorted[$event];
    }

    /**
     * @param Closure|array{0: class-string, 1: string}|class-string $listener
     */
    private function callable(Closure|array|string $listener): callable
    {
        if ($listener instanceof Closure) {
            return $listener;
        }
        if (is_array($listener)) {
            $callable = [$this->container->get($listener[0]), $listener[1]];
            return is_callable($callable) ? $callable : throw new InvalidArgumentException("{$listener[0]}::{$listener[1]}() cannot be called.");
        }
        $object = $this->container->get($listener);
        return is_callable($object) ? $object : throw new InvalidArgumentException("{$listener} is not invokable.");
    }
}
