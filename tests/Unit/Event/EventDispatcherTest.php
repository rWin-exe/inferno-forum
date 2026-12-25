<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Event;

use Inferno\Event\EventDispatcher;
use Inferno\Kernel\Container;
use Inferno\Support\Logger;
use Inferno\Tests\Support\ExtensionFixtures;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EventDispatcherTest extends TestCase
{
    private string $logs;

    protected function setUp(): void
    {
        $this->logs = ExtensionFixtures::directory();
        DispatcherFixtureListener::$built = 0;
    }

    protected function tearDown(): void
    {
        ExtensionFixtures::remove($this->logs);
    }

    public function testRunsListenersByPriorityThenInTheOrderTheyWereAdded(): void
    {
        $events = $this->dispatcher(rethrow: true);
        $add = static fn (string $name): \Closure => static function (DispatcherFixtureEvent $e) use ($name): void {
            $e->seen[] = $name;
        };
        $events->listen(DispatcherFixtureEvent::class, $add('first'));
        $events->listen(DispatcherFixtureEvent::class, $add('urgent'), priority: 10);
        $events->listen(DispatcherFixtureEvent::class, $add('second'));
        $events->listen(DispatcherFixtureEvent::class, $add('late'), priority: -5);
        $events->listen(DispatcherFixtureEvent::class, $add('also urgent'), priority: 10);

        $event = $events->dispatch(new DispatcherFixtureEvent());

        self::assertSame(['urgent', 'also urgent', 'first', 'second', 'late'], $event->seen);
        self::assertTrue($events->hasListeners(DispatcherFixtureEvent::class));
        self::assertFalse($events->hasListeners(\stdClass::class));
    }

    public function testBuildsListenerClassesOnlyWhenTheirEventHappens(): void
    {
        $events = $this->dispatcher(rethrow: true);
        $events->listen(DispatcherFixtureEvent::class, [DispatcherFixtureListener::class, 'handle']);
        $events->listen(DispatcherFixtureEvent::class, DispatcherFixtureListener::class);
        $events->listen(\stdClass::class, DispatcherFixtureListener::class);
        self::assertSame(0, DispatcherFixtureListener::$built);

        $event = $events->dispatch(new DispatcherFixtureEvent());

        self::assertSame(['handle', 'invoke'], $event->seen);
        self::assertSame(1, DispatcherFixtureListener::$built, 'The container builds a listener class once.');
    }

    public function testThrowsWhereTheAuthorShouldSeeIt(): void
    {
        $events = $this->dispatcher(rethrow: true);
        $events->listen(DispatcherFixtureEvent::class, static fn () => throw new RuntimeException('Broken listener'), owner: 'acme/broken');
        $events->listen(DispatcherFixtureEvent::class, static function (DispatcherFixtureEvent $e): void {
            $e->seen[] = 'after';
        });

        $this->expectExceptionMessage('Broken listener');
        $events->dispatch(new DispatcherFixtureEvent());
    }

    public function testLogsFailuresInProductionAndRunsTheRest(): void
    {
        $events = $this->dispatcher(rethrow: false);
        $events->listen(DispatcherFixtureEvent::class, static fn () => throw new RuntimeException('Broken listener'), owner: 'acme/broken');
        $events->listen(DispatcherFixtureEvent::class, [DispatcherFixtureListener::class, 'missing'], owner: 'acme/typo');
        $events->listen(DispatcherFixtureEvent::class, static function (DispatcherFixtureEvent $e): void {
            $e->seen[] = 'after';
        });

        $event = $events->dispatch(new DispatcherFixtureEvent());

        self::assertSame(['after'], $event->seen);
        $messages = array_map(static fn (string $line): string => (string) json_decode($line, true)['message'], file($this->logs . '/inferno-' . gmdate('Y-m-d') . '.log', FILE_IGNORE_NEW_LINES) ?: []);
        self::assertSame([
            'A listener of acme/broken failed on ' . DispatcherFixtureEvent::class . ': Broken listener',
            'A listener of acme/typo failed on ' . DispatcherFixtureEvent::class . ': ' . DispatcherFixtureListener::class . '::missing() cannot be called.',
        ], $messages);
    }

    public function testRefusesListenerClassesThatCannotBeCalled(): void
    {
        $events = $this->dispatcher(rethrow: true);
        $events->listen(DispatcherFixtureEvent::class, DispatcherFixtureEvent::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not invokable');
        $events->dispatch(new DispatcherFixtureEvent());
    }

    private function dispatcher(bool $rethrow): EventDispatcher
    {
        return new EventDispatcher(new Container(), new Logger($this->logs), $rethrow);
    }
}

final class DispatcherFixtureEvent
{
    /** @var list<string> */
    public array $seen = [];
}

final class DispatcherFixtureListener
{
    public static int $built = 0;

    public function __construct()
    {
        self::$built++;
    }

    public function handle(DispatcherFixtureEvent $event): void
    {
        $event->seen[] = 'handle';
    }

    public function __invoke(DispatcherFixtureEvent $event): void
    {
        $event->seen[] = 'invoke';
    }
}
