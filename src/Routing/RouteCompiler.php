<?php

declare(strict_types=1);

namespace Inferno\Routing;

use Inferno\Routing\Attribute\CacheForGuests;
use Inferno\Routing\Attribute\Route;
use Inferno\Routing\Attribute\RouteGroup;
use LogicException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;

/**
 * Turns attribute-declared routes into a compact, var_export()-able table:
 * static paths go into a hash map, dynamic paths into chunked PCRE regexes
 * using branch-reset groups and (*MARK) verbs, so one preg_match() call
 * tests a whole chunk of routes at once.
 */
final class RouteCompiler
{
    public const array TYPES = [
        'int' => '[0-9]{1,18}',
        'slug' => '[a-z0-9]+(?:-[a-z0-9]+)*',
        'token' => '[A-Za-z0-9_-]+',
        'alpha' => '[A-Za-z]+',
        'hex' => '[0-9a-f]+',
        // As in HTML's lang attribute: "de", "pt-BR".
        'language' => '[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*',
        // One part of an address that is not only a number.
        'word' => '(?![0-9]+(?:/|$))[^/]+',
        // Nothing: for an address that ends with a slash, as the board's own never do.
        'end' => '',
        'any' => '.+',
        '' => '[^/]+',
    ];

    private const int CHUNK_SIZE = 24;
    /** How the regex of a path below a directory of any depth begins ("/{base:any}/topic/{id:int}"). */
    private const string BELOW_ANY = '/(.+)/';

    /**
     * @param iterable<class-string> $controllers
     * @return array<string, mixed>
     */
    public function compile(iterable $controllers): array
    {
        return $this->build($this->routes($controllers));
    }

    /**
     * The routes the controllers declare, not yet checked against each other.
     *
     * @param iterable<class-string> $controllers
     * @return list<array{handler: array{0: class-string, 1: string}, name: ?string, path: string, methods: list<string>, middleware: list<class-string<\Inferno\Http\Middleware>>, csrf: bool, guest_cache: bool}>
     */
    public function routes(iterable $controllers): array
    {
        $routes = [];
        foreach ($controllers as $class) {
            $reflection = new ReflectionClass($class);
            $group = ($reflection->getAttributes(RouteGroup::class)[0] ?? null)?->newInstance() ?? new RouteGroup();

            foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($method->getAttributes(Route::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                    $route = $attribute->newInstance();
                    $path = rtrim($group->prefix . $route->path, '/') ?: '/';
                    $routes[] = [
                        'handler' => [$class, $method->getName()],
                        'name' => $route->name !== null ? $group->name . $route->name : null,
                        'path' => $path,
                        'methods' => $route->methods,
                        'middleware' => [...$group->middleware, ...$route->middleware],
                        'csrf' => $route->csrf,
                        'guest_cache' => $method->getAttributes(CacheForGuests::class) !== [],
                    ];
                }
            }
        }

        return $routes;
    }

    /**
     * @param list<array{handler: array{0: class-string, 1: string}, name: ?string, path: string, methods: list<string>, middleware: list<class-string<\Inferno\Http\Middleware>>, csrf: bool, guest_cache?: bool}> $routes
     * @return array<string, mixed>
     */
    public function build(array $routes): array
    {
        $table = ['routes' => [], 'static' => [], 'dynamic' => [], 'named' => []];
        $dynamicByMethod = [];

        foreach ($routes as $index => $route) {
            [$regex, $params, $isStatic] = $this->compilePath($route['path']);

            $table['routes'][$index] = [
                'handler' => $route['handler'],
                'name' => $route['name'],
                'path' => $route['path'],
                'params' => $params,
                'middleware' => $route['middleware'],
                'csrf' => $route['csrf'],
                'guest_cache' => $route['guest_cache'] ?? false,
            ];

            if ($route['name'] !== null) {
                if (isset($table['named'][$route['name']])) {
                    throw new LogicException("Duplicate route name '{$route['name']}'.");
                }
                $table['named'][$route['name']] = $index;
            }

            foreach ($route['methods'] as $method) {
                if ($isStatic) {
                    if (isset($table['static'][$method][$route['path']])) {
                        throw new LogicException("Duplicate route {$method} {$route['path']}.");
                    }
                    $table['static'][$method][$route['path']] = $index;
                } else {
                    $dynamicByMethod[$method][] = [$this->specificity($route['path']), $regex . "(*MARK:{$index})"];
                }
            }
        }

        foreach ($dynamicByMethod as $method => $entries) {
            // Most specific first, so "/threads/{id}/edit" wins over "/threads/{id}[/{slug}]"
            // regardless of declaration order. usort is stable, keeping ties in order.
            usort($entries, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
            $patterns = array_column($entries, 1);
            $below = array_filter($patterns, static fn (string $pattern): bool => str_starts_with($pattern, self::BELOW_ANY));
            foreach (array_chunk(array_diff_key($patterns, $below), self::CHUNK_SIZE) as $chunk) {
                $table['dynamic'][$method][] = '~^(?|' . implode('|', $chunk) . ')$~';
            }
            // Those below any directory come last, and share it: the shortest that fits any of them.
            // So the first word from the left decides, and "/forum/u/jane/discussions" is about "/u/jane".
            if ($below !== []) {
                $table['dynamic'][$method][] = '~^/(.+?)/(?|' . implode('|', array_map(static fn (string $pattern): string => substr($pattern, strlen(self::BELOW_ANY)), $below)) . ')$~';
            }
        }

        return $table;
    }

    /**
     * @return array{0: string, 1: array<string, string>, 2: bool} regex body, param name => type, is static
     */
    public function compilePath(string $path): array
    {
        $optional = null;
        if (preg_match('~^(.*?)\[(.+)\]$~', $path, $m) === 1) {
            [$path, $optional] = [$m[1], $m[2]];
        }

        $params = [];
        $regex = $this->compileSegment($path, $params);
        if ($optional !== null) {
            $regex .= '(?:' . $this->compileSegment($optional, $params) . ')?';
        }

        return [$regex, $params, $params === [] && $optional === null];
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int} sortable: [begins with a literal, no optional part, literal segments, literal length]
     */
    private function specificity(string $path): array
    {
        $hasOptional = str_ends_with($path, ']');
        $required = $hasOptional ? substr($path, 0, (int) strrpos($path, '[')) : $path;
        $segments = array_filter(explode('/', $required), static fn (string $s): bool => $s !== '');
        $literal = array_filter($segments, static fn (string $s): bool => !str_contains($s, '{'));

        return [str_starts_with($path, '/{') ? 0 : 1, $hasOptional ? 0 : 1, count($literal), strlen(implode('', $literal))];
    }

    /**
     * @param array<string, string> $params
     */
    private function compileSegment(string $segment, array &$params): string
    {
        $parts = preg_split('~(\{[a-zA-Z_][a-zA-Z0-9_]*(?::[a-z]+)?\})~', $segment, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $regex = '';
        foreach ($parts as $part) {
            if (preg_match('~^\{([a-zA-Z_][a-zA-Z0-9_]*)(?::([a-z]+))?\}$~', $part, $m) === 1) {
                $type = $m[2] ?? '';
                if (!isset(self::TYPES[$type])) {
                    throw new LogicException("Unknown route parameter type '{$type}' in '{$segment}'.");
                }
                $params[$m[1]] = $type;
                $regex .= '(' . self::TYPES[$type] . ')';
            } else {
                $regex .= preg_quote($part, '~');
            }
        }
        return $regex;
    }
}
