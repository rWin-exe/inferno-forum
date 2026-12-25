<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

/**
 * Where extensions written by tests note the events they receive, so the
 * test can see what was dispatched, in which order and with what.
 */
final class RecordedEvents
{
    /** @var list<object> */
    public static array $events = [];

    public static function record(object $event): void
    {
        self::$events[] = $event;
    }

    /**
     * @return list<class-string>
     */
    public static function classes(): array
    {
        return array_map(static fn (object $event): string => $event::class, self::$events);
    }

    public static function reset(): void
    {
        self::$events = [];
    }
}
