<?php

declare(strict_types=1);

namespace Inferno\Event;

use Closure;
use InvalidArgumentException;

/**
 * `bin/inferno cron` is running its periodic maintenance. Listeners add tasks
 * of their own, which run after the board's, each on its own: one that fails
 * is reported and the others still run. A task returns how many things it
 * handled, as the board's tasks do, for the command's output.
 */
final class CronRunning
{
    /** @var list<array{label: string, owner: string, task: Closure(): int|array{0: class-string, 1: string}}> */
    private array $tasks = [];

    /**
     * @param Closure(): int|array{0: class-string, 1: string} $task a closure, or [Class::class, 'method'],
     *        built by the container only when the task runs
     * @param string $owner who added it (an extension's id), shown with the task
     */
    public function task(string $label, Closure|array $task, string $owner = ''): void
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 60) {
            throw new InvalidArgumentException('A cron task needs a label of at most 60 characters.');
        }
        foreach ($this->tasks as $existing) {
            if ($existing['label'] === $label && $existing['owner'] === $owner) {
                throw new InvalidArgumentException("There is already a cron task \"{$label}\".");
            }
        }
        $this->tasks[] = ['label' => $label, 'owner' => $owner, 'task' => $task];
    }

    /**
     * @return list<array{label: string, owner: string, task: Closure(): int|array{0: class-string, 1: string}}>
     */
    public function tasks(): array
    {
        return $this->tasks;
    }
}
