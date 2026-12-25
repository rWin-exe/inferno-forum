<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\View;

use Inferno\Kernel\Config;
use Inferno\Kernel\Container;
use Inferno\Tests\Support\ExtensionFixtures;
use Inferno\View\Engine;
use Inferno\View\Hooks;
use Inferno\View\Runtime;
use Inferno\View\SafeHtml;
use Inferno\View\TemplateException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * `@hook(...)` in templates: what extensions put there, in which order, with
 * which data, and what happens when one of them fails.
 */
final class TemplateHookTest extends TestCase
{
    private string $directory;
    private Hooks $hooks;
    /** @var list<array{string, string, string}> error message, extension, hook */
    private array $failures = [];

    protected function setUp(): void
    {
        $this->directory = ExtensionFixtures::directory();
        mkdir($this->directory . '/views');
        mkdir($this->directory . '/cache');
        $this->hooks = new Hooks();
    }

    protected function tearDown(): void
    {
        ExtensionFixtures::remove($this->directory);
    }

    public function testRendersViewsAndClosuresInTheOrderTheyWereAdded(): void
    {
        $this->extensionView('count', '[{{ $n }}]');
        $this->extensionView('sum', '({{ $n }}+{{ $extra }})');
        $this->hooks->add('thread.top', 'acme/hello::count', 'acme/hello');
        $this->hooks->add('thread.top', static fn (array $data): string => "<b>{$data['n']} on {$data['board']}</b>", 'acme/hello');
        $this->hooks->add('thread.top', static fn (): SafeHtml => new SafeHtml('<i>ok</i>'), 'acme/other');
        $this->hooks->add('thread.top', 'acme/hello::sum', 'acme/hello', static fn (array $data): array => ['extra' => $data['n'] + 1]);

        $engine = $this->engine();
        $engine->share('board', 'Test board');
        self::assertSame('<p>[3]&lt;b&gt;3 on Test board&lt;/b&gt;<i>ok</i>(3+4)</p>', $this->render($engine, "<p>@hook('thread.top', ['n' => 3])</p>"));
    }

    public function testAHookWithoutHandlersRendersNothing(): void
    {
        $this->hooks->add('thread.top', static fn (): string => 'elsewhere');

        self::assertSame('ab', $this->render($this->engine(), "a@hook('layout.end')b"));
        self::assertSame('ab', $this->render(new Engine($this->directory . '/views', $this->directory . '/cache'), "a@hook('thread.top')b"));
    }

    public function testDataProvidersCanBeClassesBuiltByTheContainer(): void
    {
        Runtime::boot(new Container(new Config([])));
        $this->extensionView('greeting', '{{ $greeting }}, {{ $name }}');
        $this->hooks->add('member.profile', 'acme/hello::greeting', 'acme/hello', [TemplateHookProvider::class, 'greet']);

        self::assertSame('Hello, Mira', $this->render($this->engine(), "@hook('member.profile', ['name' => 'Mira'])"));
    }

    public function testAFailingExtensionIsLeftOutOfThePage(): void
    {
        $this->extensionView('broken', "@push('end')<script>half</script>{{ not_a_function() }}@endpush", 'acme/broken');
        $this->hooks->add('thread.top', 'acme/broken::broken', 'acme/broken');
        $this->hooks->add('thread.top', static fn (): string => throw new RuntimeException('Closure failed'), 'acme/closure');
        $this->hooks->add('thread.top', static fn (): string => 'still here', 'acme/fine');

        $page = $this->render($this->engine(['acme/broken' => '1.0.0'], report: true), "<main>@hook('thread.top')</main>@push('end')<em>page</em>@endpush|@stack('end')");

        self::assertSame('<main>still here</main>|<em>page</em>', $page);
        self::assertSame([['acme/broken', 'thread.top'], ['acme/closure', 'thread.top']], array_map(static fn (array $f): array => [$f[1], $f[2]], $this->failures));
        self::assertStringContainsString('not_a_function', $this->failures[0][0]);
        self::assertSame('Closure failed', $this->failures[1][0]);
    }

    public function testFailuresAreThrownWhereTheAuthorShouldSeeThem(): void
    {
        $this->hooks->add('thread.top', static fn (): string => throw new RuntimeException('Closure failed'), 'acme/closure');

        $this->expectExceptionMessage('Closure failed');
        $this->render($this->engine(), "@hook('thread.top')");
    }

    public function testOnlyExtensionsThatRunHaveViews(): void
    {
        $this->extensionView('count', 'x');
        $engine = $this->engine();

        self::assertTrue($engine->exists('acme/hello::count'));
        self::assertFalse($engine->exists('acme/gone::count'));
        self::assertFalse($engine->exists('acme/hello::../secret'));

        $this->hooks->add('thread.top', 'acme/gone::count', 'acme/gone');
        $this->expectException(TemplateException::class);
        $this->expectExceptionMessage('Template not found: acme/gone::count');
        $this->render($engine, "@hook('thread.top')");
    }

    public function testCompiledViewsAreNamedForTheExtensionsVersion(): void
    {
        $this->extensionView('parts/count', '{{ $n }}');
        $this->hooks->add('thread.top', 'acme/hello::parts/count', 'acme/hello');

        self::assertSame('5', $this->render($this->engine(), "@hook('thread.top', ['n' => 5])"));
        self::assertFileExists($this->directory . '/cache/ext.acme.hello.1.2.0~parts.count.php');
        self::assertSame(2, $this->engine()->warm(), 'Warming compiles the board\'s views and the extensions\'.');
    }

    public function testThereAreOnlyTheBoardsHooks(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->hooks->add('thread.bottom', static fn (): string => '');
    }

    /**
     * @param array<string, string> $versions extension id => version, besides acme/hello 1.2.0
     */
    private function engine(array $versions = [], bool $report = false): Engine
    {
        $directories = ['acme/hello' => [$this->directory . '/ext/acme/hello/views', '1.2.0']];
        foreach ($versions as $id => $version) {
            $directories[$id] = [$this->directory . '/ext/' . $id . '/views', $version];
        }
        return new Engine(
            $this->directory . '/views',
            $this->directory . '/cache',
            checkFreshness: true,
            hooks: $this->hooks,
            extensionViews: static fn (): array => $directories,
            hookFailed: $report ? function (Throwable $e, string $owner, string $hook): void {
                $this->failures[] = [$e->getMessage(), $owner, $hook];
            } : null,
        );
    }

    private function render(Engine $engine, string $template): string
    {
        file_put_contents($this->directory . '/views/page.html', $template);
        return $engine->render('page');
    }

    private function extensionView(string $name, string $source, string $id = 'acme/hello'): void
    {
        ExtensionFixtures::put($this->directory . '/ext/' . $id . '/views/' . $name . '.html', $source);
    }
}

final class TemplateHookProvider
{
    /**
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    public function greet(array $data): array
    {
        return ['greeting' => 'Hello'];
    }
}
