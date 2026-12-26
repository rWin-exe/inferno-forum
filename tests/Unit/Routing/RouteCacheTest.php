<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Routing;

use Inferno\Http\Controller\HomeController;
use Inferno\Routing\RouteCache;
use Inferno\Routing\Router;
use Inferno\Tests\Support\ExtensionFixtures;
use PHPUnit\Framework\TestCase;

/**
 * Extensions' pages join the board's, unless they would take an address or
 * a route name that is already taken: then that extension's pages are left
 * out, and the reason is kept for the Admin control panel.
 */
final class RouteCacheTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = ExtensionFixtures::directory();
    }

    protected function tearDown(): void
    {
        ExtensionFixtures::remove($this->directory);
    }

    public function testExtensionsThatWouldTakeTakenRoutesAreLeftOut(): void
    {
        $extensions = [
            'test/fine' => $this->controller('RouteFine', "#[Get('/fine-page', name: 'fine-page')]"),
            'test/clash' => $this->controller('RouteClash', "#[Get('/', name: 'clash-home')]"),
            'test/name' => $this->controller('RouteName', "#[Get('/other-page', name: 'home')]"),
            'test/second' => $this->controller('RouteSecond', "#[Get('/fine-page', name: 'second-page')]"),
            'test/dynamic' => $this->controller('RouteDynamic', "#[Get('/pages/{id:int}', name: 'dynamic-page')]"),
        ];
        $cache = new RouteCache(dirname(__DIR__, 3) . '/src', $this->directory . '/routes.php', checkFreshness: true, extensions: $extensions);

        $table = $cache->load();
        $router = new Router($table);

        self::assertSame([
            'test/clash' => 'Duplicate route GET /.',
            'test/name' => "Duplicate route name 'home'.",
            'test/second' => 'Duplicate route GET /fine-page.',
        ], $router->skippedExtensions());
        self::assertSame('/fine-page', $router->url('fine-page'));
        self::assertSame('/pages/7', $router->url('dynamic-page', ['id' => 7]));
        self::assertSame('home', $router->match('GET', '/')->name);
        self::assertSame('fine-page', $router->match('GET', '/fine-page')->name);
        self::assertFileExists($this->directory . '/routes.php');

        // The board alone: none of their pages, nothing skipped.
        $board = new Router($cache->withExtensions([])->compile());
        self::assertSame([], $board->skippedExtensions());
        self::assertFalse($board->has('fine-page'));
    }

    public function testTheCacheIsRebuiltWhenAnExtensionsControllersChange(): void
    {
        $extensions = ['test/stale' => $this->controller('RouteStale', "#[Get('/stale-page', name: 'stale-page')]")];
        $file = $this->directory . '/routes.php';
        new RouteCache(dirname(__DIR__, 3) . '/src', $file, checkFreshness: true, extensions: $extensions)->load();
        file_put_contents($file, '<?php return ' . var_export(['routes' => [], 'static' => [], 'dynamic' => [], 'named' => [], 'marker' => true], true) . ';');
        touch($file, time() - 10);

        $table = new RouteCache(dirname(__DIR__, 3) . '/src', $file, checkFreshness: true, extensions: $extensions)->load();

        self::assertArrayNotHasKey('marker', $table);
        self::assertTrue(new Router($table)->has('stale-page'));
    }

    /** PHP on Windows separates the directories in the paths it finds with "\". */
    public function testControllersAreFoundInPathsWithBackslashes(): void
    {
        // Two directories on Windows; elsewhere one with a "\" in its name, which gives the same kind of path.
        ExtensionFixtures::put($this->directory . '/src/Http\Controller/HomeController.php', '');
        $cache = new RouteCache($this->directory . '/src', $this->directory . '/routes.php', checkFreshness: true);

        self::assertSame([HomeController::class], $cache->discover());
        self::assertSame('home', new Router($cache->load())->match('GET', '/')->name);
    }

    /**
     * Writes a controller with one route into an extension's src/ and loads it.
     *
     * @return array{0: string, 1: string} src directory and namespace, as RouteCache takes them
     */
    private function controller(string $name, string $attribute): array
    {
        $namespace = 'Inferno\\Tests\\Fixture\\' . $name . '\\';
        $source = $this->directory . '/' . $name . '/src';
        ExtensionFixtures::put($source . '/Controller/PageController.php', <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace}Controller;

            use Inferno\\Http\\Controller;
            use Inferno\\Http\\Response;
            use Inferno\\Routing\\Attribute\\Get;

            final class PageController extends Controller
            {
                {$attribute}
                public function show(): Response
                {
                    return new Response('{$name}');
                }
            }
            PHP);
        require_once $source . '/Controller/PageController.php';
        return [$source, $namespace];
    }
}
