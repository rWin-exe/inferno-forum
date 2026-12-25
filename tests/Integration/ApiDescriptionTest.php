<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\Description\Endpoints;
use Inferno\Api\Description\OpenApi;
use Inferno\Api\Description\Operation;
use Inferno\Api\Description\Schemas;
use Inferno\Http\Controller\Api\AdminApiController;
use Inferno\Http\Controller\Api\ModerationApiController;
use Inferno\Http\Controller\Api\V1Controller;
use Inferno\Routing\RouteCompiler;
use Inferno\Settings\Settings;
use Inferno\Support\Value;

/**
 * The OpenAPI description: complete, sound, and what the board serves. That
 * it is right is checked with every API call of all other tests (ApiContract).
 */
final class ApiDescriptionTest extends IntegrationTestCase
{
    public function testEveryRouteIsDescribedAndNothingElse(): void
    {
        $routes = [];
        foreach (new RouteCompiler()->routes([V1Controller::class, ModerationApiController::class, AdminApiController::class]) as $route) {
            foreach (array_diff($route['methods'], ['HEAD']) as $method) {
                $routes[] = $method . ' ' . preg_replace('/\{(\w+):\w+\}/', '{$1}', substr($route['path'], strlen('/api/v1')));
            }
        }
        $described = array_map(static fn (Operation $o): string => "{$o->method} {$o->path}", Endpoints::all());
        sort($routes);
        sort($described);
        self::assertNotSame([], $routes);
        self::assertSame($routes, $described);
        self::assertCount(count($described), array_unique(array_map(static fn (Operation $o): string => $o->id, Endpoints::all())), 'Names for clients are unique.');
    }

    public function testTheGuideNamesEveryCall(): void
    {
        $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/API.md');
        self::assertSame([], array_values(array_filter(
            array_map(static fn (Operation $o): string => "{$o->method} {$o->path}", Endpoints::all()),
            static fn (string $call): bool => !str_contains($guide, "`{$call}`"),
        )));
    }

    public function testTheDocumentIsSound(): void
    {
        $document = OpenApi::document('https://forum.example.com/api/v1', 'Test');
        $json = json_encode($document, JSON_THROW_ON_ERROR);
        // Every reference leads somewhere, and every named schema is used.
        preg_match_all('~"\$ref":"#\\\\/components\\\\/(schemas|responses)\\\\/(\w+)"~', $json, $m);
        $used = array_values(array_unique($m[2]));
        $known = [...array_keys(Schemas::all()), ...array_keys(Value::map(Value::map($document['components'])['responses']))];
        self::assertSame([], array_diff($used, $known));
        self::assertSame([], array_diff($known, $used));
        foreach (Endpoints::all() as $operation) {
            self::assertArrayHasKey($operation->tag, Endpoints::TAGS);
            self::assertSame($operation->status === 204, $operation->data === null, "{$operation->id}: 204 has no body, everything else has.");
        }
    }

    public function testTheBoardServesIt(): void
    {
        $answer = $this->newClient()->get('/api/v1/openapi.json')->assertOk();
        $document = $answer->json();
        self::assertSame(['3.1.0', 'Test Board: REST API', [['url' => 'http://localhost/api/v1']]], [$document['openapi'], $document['info']['title'], $document['servers']]);
        self::assertSame(['get', 'patch', 'delete'], array_keys($document['paths']['/threads/{id}']));

        // A board that guests may not enter tells them nothing, not even this.
        $this->app()->container->get(Settings::class)->save(['board_closed' => true]);
        $this->newClient()->get('/api/v1/openapi.json')->assertStatus(503);
    }

    public function testTheReferenceShowsEveryCall(): void
    {
        $page = $this->newClient()->get('/help/api', ['Accept-Language' => 'de'])->assertOk()->assertSee('lang="en"')->assertSee('/api/v1/openapi.json');
        foreach (Endpoints::all() as $operation) {
            $page->assertSee('id="' . $operation->id . '"')->assertSee(htmlspecialchars($operation->summary, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5));
        }
    }
}
