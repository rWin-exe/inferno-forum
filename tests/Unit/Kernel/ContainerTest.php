<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Kernel;

use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Kernel\Config;
use Inferno\Kernel\Container;
use Inferno\Kernel\Exception\ContainerException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Container::class)]
final class ContainerTest extends TestCase
{
    protected function setUp(): void
    {
        Built::$names = [];
    }

    public function testGivesAServiceWhatItAsksFor(): void
    {
        $container = new Container(new Config(['app' => ['name' => 'Embers']]));
        $service = $container->get(Kitchen::class);
        self::assertSame('Embers', $service->name);
        self::assertSame(4, $service->plates);
        self::assertNull($service->guest);
        self::assertSame('warm', $service->stove->state());
        self::assertSame($service, $container->get(Kitchen::class));
        self::assertSame($service->stove, $container->get(Stove::class));
    }

    public function testBuildsWhatAServiceAsksForWhenItIsFirstUsed(): void
    {
        $container = new Container(new Config(['app' => ['name' => 'Embers']]));
        $service = $container->get(Kitchen::class);
        self::assertSame(['kitchen'], Built::$names);

        // Handing it on is no use of it.
        $stove = $service->stove;
        self::assertInstanceOf(Stove::class, $stove);
        self::assertSame(['kitchen'], Built::$names);

        self::assertSame('warm', $stove->state());
        self::assertSame(['kitchen', 'stove'], Built::$names);
        self::assertSame('oak', $stove->wood());
        self::assertSame(['kitchen', 'stove', 'shed'], Built::$names);
        $stove->state();
        self::assertSame(['kitchen', 'stove', 'shed'], Built::$names);
    }

    public function testServicesCanNeedEachOther(): void
    {
        $container = new Container();
        self::assertSame('left, right, left', $container->get(Left::class)->names());
    }

    public function testInterfacesFactoriesAndInstances(): void
    {
        $container = new Container();
        $container->bind(Fuel::class, Shed::class);
        self::assertSame('oak', $container->get(Fuel::class)->kind());
        self::assertSame($container->get(Fuel::class), $container->get(Fuel::class));

        $container->factory('ticket', static fn (): object => new \ArrayObject());
        self::assertNotSame($container->get('ticket'), $container->get('ticket'));
        $container->singleton('shared', static fn (): object => new \ArrayObject());
        self::assertFalse($container->resolved('shared'));
        self::assertSame($container->get('shared'), $container->get('shared'));
        self::assertTrue($container->resolved('shared'));

        $given = new Shed();
        $container->instance(Shed::class, $given);
        self::assertSame($given, $container->get(Shed::class));
    }

    public function testCallsAMethodWithWhatIsAtHand(): void
    {
        $container = new Container(new Config(['app' => ['name' => 'Embers']]));
        $shed = new Shed();
        // By name, by class, and the rest from the container.
        self::assertSame('7 oak warm soup', $container->call(new Waiter(), 'serve', ['id' => 7, Shed::class => $shed]));
    }

    public function testSaysWhatIsMissing(): void
    {
        $container = new Container();
        foreach ([
            [Kitchen::class, "no config loaded"],
            [Fuel::class, 'has no binding'],
            ['Nowhere', 'is not an existing class'],
            [Picky::class, 'Unable to resolve parameter $number (int)'],
        ] as [$id, $message]) {
            try {
                $container->get($id);
                self::fail("{$id} was built.");
            } catch (ContainerException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testAnErrorShowsWhereTheServiceIsUsed(): void
    {
        $container = new Container();
        $asks = $container->get(AsksForPicky::class);
        for ($i = 0; $i < 2; $i++) {
            try {
                $asks->picky->number();
                self::fail('It has no number.');
            } catch (ContainerException $e) {
                self::assertStringContainsString('$number', $e->getMessage());
            }
        }
    }
}

final class Built
{
    /** @var list<string> */
    public static array $names = [];
}

interface Fuel
{
    public function kind(): string;
}

final class Shed implements Fuel
{
    private string $kind = '';

    public function __construct(string $wood = 'oak')
    {
        Built::$names[] = 'shed';
        $this->kind = $wood;
    }

    #[\Override]
    public function kind(): string
    {
        return $this->kind;
    }
}

final class Stove
{
    private string $state;

    public function __construct(private readonly Shed $shed)
    {
        Built::$names[] = 'stove';
        $this->state = 'warm';
    }

    public function state(): string
    {
        return $this->state;
    }

    public function wood(): string
    {
        return $this->shed->kind();
    }
}

final readonly class Kitchen
{
    public function __construct(
        public Stove $stove,
        #[FromConfig('app.name')] public string $name,
        #[FromConfig('app.plates')] public int $plates = 4,
        public ?Fuel $guest = null,
    ) {
        Built::$names[] = 'kitchen';
    }
}

final readonly class Left
{
    public function __construct(private Right $right)
    {
    }

    public function names(): string
    {
        return 'left, ' . $this->right->names();
    }

    public function name(): string
    {
        return 'left';
    }
}

final readonly class Right
{
    public function __construct(private Left $left)
    {
    }

    public function names(): string
    {
        return 'right, ' . $this->left->name();
    }
}

final class Waiter
{
    public function serve(Shed $shed, Stove $stove, int $id, string $dish = 'soup'): string
    {
        return "{$id} {$shed->kind()} {$stove->state()} {$dish}";
    }
}

final readonly class Picky
{
    public function __construct(private int $number)
    {
    }

    public function number(): int
    {
        return $this->number;
    }
}

final readonly class AsksForPicky
{
    public function __construct(public Picky $picky)
    {
    }
}
