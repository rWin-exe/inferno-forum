<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Routing;

use Inferno\Http\Exception\MethodNotAllowedException;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Routing\RouteCompiler;
use Inferno\Routing\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $route = static fn (string $name, string $path, array $methods = ['GET', 'HEAD']): array => [
            'handler' => [self::class, $name], 'name' => $name, 'path' => $path, 'methods' => $methods, 'middleware' => [], 'csrf' => true,
        ];
        $this->router = new Router(new RouteCompiler()->build([
            $route('home', '/'),
            $route('thread', '/threads/{id:int}[/{slug:slug}]'),
            $route('thread.edit', '/threads/{id:int}/edit'),
            $route('thread.reply', '/threads/{id:int}/reply', ['POST']),
            $route('member', '/members/{id:int}[/{slug:slug}]'),
            $route('reset', '/password/reset/{token:token}'),
            // Old addresses, also below the directory the old forum lived in.
            $route('old.user', '/u/{name}[/{rest:any}]'),
            $route('old.user.below', '/{base:any}/u/{name}[/{rest:any}]'),
            $route('old.list', '/discussions[/{rest:any}]'),
            $route('old.list.below', '/{base:any}/discussions[/{rest:any}]'),
            $route('old.discussion.below', '/{base:any}/discussion/{path:any}'),
            $route('old.topic.below', '/{base:any}/t/{first}/{rest:any}'),
            $route('old.script', '/{script:any}.php'),
            // Old addresses that look like the board's own, but for a slash at their end, a number after a dot, or words.
            $route('old.number', '/threads/{id:int}/{slash:end}'),
            $route('old.thread', '/threads/{title}.{id:int}[/{rest:any}]'),
            $route('tag', '/tags/{id:int}[/{slug:slug}]'),
            $route('old.tag', '/tags/{name:word}'),
        ]));
    }

    /**
     * @return iterable<string, array{string, string, string, array<string, mixed>}>
     */
    public static function routeCases(): iterable
    {
        yield 'static root' => ['GET', '/', 'home', []];
        yield 'optional slug omitted' => ['GET', '/threads/42', 'thread', ['id' => 42, 'slug' => null]];
        yield 'optional slug present' => ['GET', '/threads/42/hello-world', 'thread', ['id' => 42, 'slug' => 'hello-world']];
        yield 'specific route beats optional slug' => ['GET', '/threads/42/edit', 'thread.edit', ['id' => 42]];
        yield 'HEAD falls back to GET' => ['HEAD', '/members/7', 'member', ['id' => 7, 'slug' => null]];
        yield 'token parameter' => ['GET', '/password/reset/aB3_-x', 'reset', ['token' => 'aB3_-x']];
        yield 'a literal beginning beats a directory' => ['GET', '/u/jane/discussions', 'old.user', ['name' => 'jane', 'rest' => 'discussions']];
        yield 'below a directory' => ['GET', '/forum/discussions', 'old.list.below', ['base' => 'forum', 'rest' => null]];
        yield 'below a deeper directory' => ['GET', '/my/forum/discussions/p2', 'old.list.below', ['base' => 'my/forum', 'rest' => 'p2']];
        yield 'the shortest directory counts' => ['GET', '/forum/u/jane/discussions', 'old.user.below', ['base' => 'forum', 'name' => 'jane', 'rest' => 'discussions']];
        yield 'also against a longer word' => ['GET', '/forum/t/discussion/12', 'old.topic.below', ['base' => 'forum', 'first' => 'discussion', 'rest' => '12']];
        yield 'a word as a name' => ['GET', '/forum/discussion/12/t/x', 'old.discussion.below', ['base' => 'forum', 'path' => '12/t/x']];
        yield 'nothing after the slash' => ['GET', '/threads/42/', 'old.number', ['id' => 42, 'slash' => null]];
        yield 'a number after a dot' => ['GET', '/threads/2021.review.42/page-2', 'old.thread', ['title' => '2021.review', 'id' => 42, 'rest' => 'page-2']];
        yield 'a number is no word' => ['GET', '/tags/42', 'tag', ['id' => 42, 'slug' => null]];
        yield 'a word with numbers is one' => ['GET', '/tags/42nd-street', 'old.tag', ['name' => '42nd-street']];
        yield 'a script in a directory' => ['GET', '/forum/viewtopic.php', 'old.script', ['script' => 'forum/viewtopic']];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('routeCases')]
    public function testMatchesRoutes(string $method, string $path, string $name, array $parameters): void
    {
        $match = $this->router->match($method, $path);
        self::assertSame($name, $match->name);
        self::assertSame($parameters, $match->parameters);
    }

    public function testIntegerParametersAreCast(): void
    {
        self::assertSame(42, $this->router->match('GET', '/threads/42')->parameters['id']);
    }

    public function testUnknownPathIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->router->match('GET', '/nope');
    }

    public function testInvalidParameterIsNotFound(): void
    {
        $this->expectException(NotFoundException::class);
        $this->router->match('GET', '/threads/abc');
    }

    public function testWrongMethodReportsAllowedMethods(): void
    {
        try {
            $this->router->match('DELETE', '/threads/42/reply');
            self::fail('Expected MethodNotAllowedException');
        } catch (MethodNotAllowedException $e) {
            self::assertSame(['GET', 'POST'], $e->allowed);
            self::assertSame('GET, POST', $e->headers['Allow']);
        }
    }

    public function testGeneratesUrls(): void
    {
        self::assertSame('/threads/5/hello?page=2', $this->router->url('thread', ['id' => 5, 'slug' => 'hello'], ['page' => 2]));
        self::assertSame('/threads/5', $this->router->url('thread', ['id' => 5, 'slug' => '']));
        self::assertSame('/threads/5#post-9', $this->router->url('thread', ['id' => 5], fragment: 'post-9'));
        self::assertSame('/password/reset/a%2Fb', $this->router->url('reset', ['token' => 'a/b']));
        // What the path has no place for goes behind it, except what is empty.
        self::assertSame('/threads/5/hello?order=helpful&page=2', $this->router->url('thread', ['id' => 5, 'slug' => 'hello', 'order' => 'helpful', 'from' => null], ['page' => 2, 'q' => '']));
        self::assertSame('/threads/5/hello', $this->router->url('thread', ['id' => 5, 'slug' => 'hello']));
    }

    public function testUnknownRoutesHaveNoAddress(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->router->url('nowhere');
    }

    public function testARouteByItsName(): void
    {
        $match = $this->router->named('old.script', ['script' => 'forum/viewtopic']);
        self::assertSame(['old.script', [self::class, 'old.script'], ['script' => 'forum/viewtopic']], [$match->name, $match->handler, $match->parameters]);
        $this->expectException(\InvalidArgumentException::class);
        $this->router->named('nowhere', []);
    }

    public function testMissingRequiredParameterThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->router->url('thread.edit', []);
    }
}
