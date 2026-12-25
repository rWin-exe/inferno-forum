<?php

declare(strict_types=1);

namespace Inferno\Routing;

use Inferno\Http\Exception\MethodNotAllowedException;
use Inferno\Http\Exception\NotFoundException;
use Inferno\Http\Middleware;
use Inferno\Support\Value;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Matches requests against the compiled route table and generates URLs.
 *
 * The table usually comes from a cache file, so the parts a request uses
 * are checked as they are read: the route it matched in full, and only the
 * path of a route it links to.
 */
final class Router
{
    /** @var array<string, array{list<array{string, ?string}>, list<array{string, ?string}>}> paths taken apart, by route name */
    private array $paths = [];

    /**
     * @param array<string, mixed> $table compiled by {@see RouteCompiler}
     */
    public function __construct(
        private readonly array $table,
        private readonly string $basePath = '',
    ) {
    }

    /**
     * @return array<string, string> extension id => why its routes were left out (they clash with others)
     */
    public function skippedExtensions(): array
    {
        return Value::stringMap($this->table['skipped'] ?? null);
    }

    public function match(string $method, string $path): RouteMatch
    {
        $found = $this->find($method, $path) ?? ($method === 'HEAD' ? $this->find('GET', $path) : null);

        if ($found === null) {
            $allowed = array_values(array_filter(
                ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
                fn (string $candidate): bool => $candidate !== $method && $this->find($candidate, $path) !== null,
            ));
            if ($allowed !== []) {
                throw new MethodNotAllowedException($allowed);
            }
            throw new NotFoundException();
        }

        [$index, $values] = $found;
        $route = $this->route($index);
        $parameters = [];
        $i = 0;
        foreach ($route['params'] as $name => $type) {
            $raw = $values[$i++] ?? null;
            $parameters[$name] = match (true) {
                $raw === null || $raw === '' => null,
                $type === 'int' => (int) $raw,
                default => rawurldecode($raw),
            };
        }

        return new RouteMatch($route['handler'], $parameters, $route['name'], $route['middleware'], $route['csrf'], $route['guest_cache']);
    }

    /**
     * A route by its name, as if its path had been asked for: for addresses
     * that only its handler can tell from ones that do not exist.
     *
     * @param array<string, int|string|null> $parameters
     */
    public function named(string $name, array $parameters): RouteMatch
    {
        $index = Value::array($this->table['named'] ?? null)[$name] ?? null;
        if (!is_int($index)) {
            throw new InvalidArgumentException("Unknown route '{$name}'.");
        }
        $route = $this->route($index);
        return new RouteMatch($route['handler'], $parameters, $route['name'], $route['middleware'], $route['csrf'], $route['guest_cache']);
    }

    /**
     * @return array{int, list<string>}|null route index and captured parameter values
     */
    private function find(string $method, string $path): ?array
    {
        $static = Value::array($this->table['static'] ?? null)[$method] ?? null;
        if (is_array($static) && is_int($static[$path] ?? null)) {
            return [$static[$path], []];
        }

        foreach (Value::strings(Value::array($this->table['dynamic'] ?? null)[$method] ?? null) as $regex) {
            if (preg_match($regex, $path, $m) === 1) {
                $index = (int) $m['MARK'];
                unset($m['MARK'], $m[0]);
                return [$index, array_values($m)];
            }
        }
        return null;
    }

    public function has(string $name): bool
    {
        return is_int(Value::array($this->table['named'] ?? null)[$name] ?? null);
    }

    /**
     * Generates a path for a named route. Parameters not consumed by the path
     * are appended as the query string; an optional trailing segment is
     * omitted when its parameters are empty.
     *
     * @param array<string, scalar|null> $parameters
     * @param array<string, scalar|null> $query
     */
    public function url(string $name, array $parameters = [], array $query = [], ?string $fragment = null): string
    {
        [$required, $optional] = $this->paths[$name] ??= $this->path($name);
        $rest = $parameters;
        $url = '';
        foreach ($required as [$text, $parameter]) {
            $url .= $text;
            if ($parameter !== null) {
                $value = $parameters[$parameter] ?? '';
                if ($value === '') {
                    throw new InvalidArgumentException("Missing parameter '{$parameter}' for route '{$name}'.");
                }
                $url .= rawurlencode((string) $value);
                unset($rest[$parameter]);
            }
        }
        if (array_all($optional, static fn (array $part): bool => $part[1] === null || ($parameters[$part[1]] ?? '') !== '')) {
            foreach ($optional as [$text, $parameter]) {
                $url .= $text;
                if ($parameter !== null) {
                    $url .= rawurlencode((string) ($parameters[$parameter] ?? ''));
                    unset($rest[$parameter]);
                }
            }
        }

        $queryParams = $rest === [] && $query === [] ? [] : array_filter([...$rest, ...$query], static fn (mixed $v): bool => $v !== null && $v !== '');
        $queryString = $queryParams === [] ? '' : '?' . http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);

        return $this->basePath . ($url === '' ? '/' : $url) . $queryString . ($fragment !== null ? '#' . rawurlencode($fragment) : '');
    }

    /**
     * A route's path taken apart, first what every address of it has and then
     * the optional segment at its end: each text with the parameter after it.
     *
     * @return array{list<array{string, ?string}>, list<array{string, ?string}>}
     */
    private function path(string $name): array
    {
        $index = Value::array($this->table['named'] ?? null)[$name] ?? null;
        if (!is_int($index)) {
            throw new InvalidArgumentException("Unknown route '{$name}'.");
        }
        $path = Value::array(Value::array($this->table['routes'] ?? null)[$index] ?? null)['path'] ?? null;
        if (!is_string($path)) {
            throw new UnexpectedValueException("The route table has no path for '{$name}'.");
        }
        $optional = '';
        if (preg_match('~^(.*?)\[(.+)\]$~', $path, $m) === 1) {
            [$path, $optional] = [$m[1], $m[2]];
        }
        $parts = static function (string $path): array {
            $parts = [];
            // Texts and the names of parameters take turns.
            $pieces = preg_split('~\{([a-zA-Z_][a-zA-Z0-9_]*)(?::[a-z]+)?\}~', $path, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            for ($i = 0; $i < count($pieces); $i += 2) {
                if ($pieces[$i] !== '' || isset($pieces[$i + 1])) {
                    $parts[] = [$pieces[$i], $pieces[$i + 1] ?? null];
                }
            }
            return $parts;
        };
        return [$parts($path), $parts($optional)];
    }

    /**
     * @return list<array{name: ?string, path: string, handler: string, middleware: list<class-string<Middleware>>}>
     */
    public function describe(): array
    {
        $routes = [];
        foreach (array_keys(Value::array($this->table['routes'] ?? null)) as $index) {
            $route = $this->route((int) $index);
            $routes[] = ['name' => $route['name'], 'path' => $route['path'], 'handler' => implode('::', $route['handler']), 'middleware' => $route['middleware']];
        }
        return $routes;
    }

    /**
     * A route of the table, checked: the controller method it calls, its
     * name, address, parameter types (name => "int" or "string") and
     * middleware, and whether it checks the CSRF token and may be cached
     * for guests.
     *
     * @return array{handler: array{0: class-string, 1: string}, name: ?string, path: string, params: array<string, string>, middleware: list<class-string<Middleware>>, csrf: bool, guest_cache: bool}
     */
    private function route(int $index): array
    {
        $route = Value::array(Value::array($this->table['routes'] ?? null)[$index] ?? null);
        $handler = Value::list($route['handler'] ?? null);
        $class = $handler[0] ?? null;
        $action = $handler[1] ?? null;
        $name = $route['name'] ?? null;
        $path = $route['path'] ?? null;
        $csrf = $route['csrf'] ?? null;
        if (!is_string($class) || !class_exists($class) || !is_string($action) || !is_string($path) || !is_bool($csrf)
            || ($name !== null && !is_string($name))) {
            throw new UnexpectedValueException("Route {$index} of the route table is malformed; clear the cache (bin/inferno cache:clear).");
        }
        $middleware = [];
        foreach (Value::list($route['middleware'] ?? null) as $each) {
            if (!is_string($each) || !is_a($each, Middleware::class, true)) {
                throw new UnexpectedValueException("Route {$index} of the route table names a middleware that does not exist.");
            }
            $middleware[] = $each;
        }
        return [
            'handler' => [$class, $action],
            'name' => $name,
            'path' => $path,
            'params' => Value::stringMap($route['params'] ?? null),
            'middleware' => $middleware,
            'csrf' => $csrf,
            'guest_cache' => ($route['guest_cache'] ?? false) === true,
        ];
    }
}
