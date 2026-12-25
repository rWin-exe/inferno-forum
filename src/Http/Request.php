<?php

declare(strict_types=1);

namespace Inferno\Http;

use Inferno\Support\Value;
use JsonException;
use Uri\Rfc3986\Uri;

/**
 * Immutable HTTP request.
 *
 * The URI is held as an RFC 3986 {@see Uri} (PHP 8.5 URI extension); derived
 * copies are produced with clone-with (PHP 8.5) so the instance never mutates.
 */
final class Request
{
    /**
     * Router/middleware supplied values (route params, matched route, …).
     *
     * @var array<string, mixed>
     */
    public readonly array $attributes = [];
    /** The directory of the website the board is in, '' at its top (see BoardAddress). */
    public readonly string $directory = '';

    /**
     * @param array<array-key, mixed> $query keys can be integers ("?0=a"), as in $_GET
     * @param array<array-key, mixed> $body
     * @param array<string, string> $cookies
     * @param array<string, UploadedFile|list<UploadedFile>> $files
     * @param array<string, mixed> $server
     */
    public function __construct(
        public readonly string $method,
        public readonly Uri $uri,
        public readonly Headers $headers = new Headers(),
        public readonly array $query = [],
        public readonly array $body = [],
        public readonly array $cookies = [],
        public readonly array $files = [],
        public readonly array $server = [],
        private readonly ?string $content = null,
    ) {
    }

    public static function fromGlobals(): self
    {
        $server = Value::map($_SERVER);
        $method = strtoupper(Value::string($server['REQUEST_METHOD'] ?? null, 'GET'));
        $headers = Headers::fromServer($server);

        $scheme = self::detectHttps($server) ? 'https' : 'http';
        $host = Value::string($server['SERVER_NAME'] ?? null, 'localhost');
        $port = Value::int($server['SERVER_PORT'] ?? null, $scheme === 'https' ? 443 : 80);
        $authority = in_array($port, [80, 443], true) ? $host : "{$host}:{$port}";
        $requestUri = Value::string($server['REQUEST_URI'] ?? null, '/');
        if (!str_starts_with($requestUri, '/')) {
            $requestUri = '/';
        }

        $uri = Uri::parse("{$scheme}://{$authority}{$requestUri}")
            ?? Uri::parse("{$scheme}://{$authority}/") ?? throw new \RuntimeException('Unparseable request URI.');

        $body = $_POST;
        $content = null;
        $contentType = strtolower($headers->get('content-type') ?? '');

        if (str_starts_with($contentType, 'application/json')) {
            $content = (string) file_get_contents('php://input');
            $body = self::decodeJson($content);
        } elseif ($method !== 'POST' && $method !== 'GET' && $method !== 'HEAD'
            && (str_starts_with($contentType, 'multipart/form-data') || str_starts_with($contentType, 'application/x-www-form-urlencoded'))) {
            // PHP 8.4: parse form bodies for non-POST methods natively.
            [$body, $parsedFiles] = request_parse_body();
            return new self($method, $uri, $headers, $_GET, $body, Value::stringMap($_COOKIE), UploadedFile::normalize($parsedFiles), $server);
        }

        return new self(
            method: $method,
            uri: $uri,
            headers: $headers,
            query: $_GET,
            body: $body,
            cookies: Value::stringMap($_COOKIE),
            files: UploadedFile::normalize($_FILES),
            server: $server,
            content: $content,
        );
    }

    /**
     * Builds a request programmatically (tests, internal sub-requests).
     *
     * @param array<string, mixed> $parameters query for GET, body otherwise
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, mixed> $server
     * @param array<string, UploadedFile|list<UploadedFile>> $files
     */
    public static function create(
        string $method,
        string $target,
        array $parameters = [],
        array $headers = [],
        array $cookies = [],
        array $server = [],
        array $files = [],
        ?string $content = null,
    ): self {
        $method = strtoupper($method);
        $uri = Uri::parse(str_contains($target, '://') ? $target : 'http://localhost' . $target)
            ?? throw new \InvalidArgumentException("Invalid request target: {$target}");

        parse_str($uri->getQuery() ?? '', $query);
        $body = [];
        if (in_array($method, ['GET', 'HEAD'], true)) {
            $query = [...$query, ...$parameters];
        } else {
            $body = $parameters;
        }
        if ($content !== null && str_starts_with(strtolower($headers['Content-Type'] ?? $headers['content-type'] ?? ''), 'application/json')) {
            $body = self::decodeJson($content);
        }

        $server = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri->getPath() . ($uri->getQuery() !== null ? '?' . $uri->getQuery() : ''),
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_USER_AGENT' => 'InfernoTest/1.0',
            'REQUEST_TIME' => time(),
            ...$server,
        ];

        return new self($method, $uri, new Headers($headers), $query, $body, $cookies, $files, $server, $content);
    }

    public function withUri(Uri $uri): self
    {
        return clone($this, ['uri' => $uri]);
    }

    /** The same request to a board in that directory of the website. */
    public function within(string $directory): self
    {
        return $directory === $this->directory ? $this : clone($this, ['directory' => $directory]);
    }

    public function withAttribute(string $name, mixed $value): self
    {
        return clone($this, ['attributes' => [...$this->attributes, $name => $value]]);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public function withAttributes(array $attributes): self
    {
        return clone($this, ['attributes' => [...$this->attributes, ...$attributes]]);
    }

    public function attribute(string $name, mixed $default = null): mixed
    {
        return $this->attributes[$name] ?? $default;
    }

    /** The name of the route that matched; empty before routing and for routes without a name. */
    public function routeName(): string
    {
        return Value::string($this->attributes['_route'] ?? null);
    }

    /**
     * The path on the board, as its routes have it: without the directory the
     * board is in. A proxy may have taken that away already.
     */
    public function path(): string
    {
        $path = $this->uri->getPath();
        if ($this->directory !== '' && ($path === $this->directory || str_starts_with($path, $this->directory . '/'))) {
            $path = substr($path, strlen($this->directory));
        }
        return $path === '' ? '/' : $path;
    }

    /** The address of the request on its website, with the query string: to link or come back to. */
    public function target(): string
    {
        $query = $this->uri->getQuery();
        return $this->directory . $this->path() . ($query !== null && $query !== '' ? '?' . $query : '');
    }

    public function isMethod(string $method): bool
    {
        return $this->method === strtoupper($method);
    }

    /** True for methods that must not change state (RFC 9110 "safe"). */
    public function isSafeMethod(): bool
    {
        return in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /** Body value first, then query string value. */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->input($key);
        return is_scalar($value) ? (string) $value : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->input($key);
        return is_numeric($value) && filter_var($value, FILTER_VALIDATE_INT) !== false ? (int) $value : $default;
    }

    /**
     * 1-based page number from the query string, clamped so absurd values
     * cannot overflow OFFSET arithmetic (pages beyond the last one are
     * redirected or rendered empty by the caller).
     */
    public function page(string $key = 'page'): int
    {
        return clamp($this->int($key, 1), 1, 100_000);
    }

    public function bool(string $key): bool
    {
        return filter_var($this->input($key), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return list<int>
     */
    public function intList(string $key): array
    {
        $value = $this->input($key, []);
        if (!is_array($value)) {
            $value = explode(',', Value::string($value));
        }
        return array_values(array_unique(array_map(intval(...), array_filter($value, is_numeric(...)))));
    }

    public function file(string $key): ?UploadedFile
    {
        $file = $this->files[$key] ?? null;
        return $file instanceof UploadedFile ? $file : null;
    }

    /** @return list<UploadedFile> the files of a field that takes several ("name[]") */
    public function files(string $key): array
    {
        $files = $this->files[$key] ?? [];
        return $files instanceof UploadedFile ? [$files] : $files;
    }

    public function header(string $name): ?string
    {
        return $this->headers->get($name);
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function content(): string
    {
        return $this->content ?? '';
    }

    /** Whether the client asked for a JSON response (fetch/XHR enhanced UI). */
    public function wantsJson(): bool
    {
        $accept = strtolower($this->header('accept') ?? '');
        return str_contains($accept, 'application/json')
            || strtolower($this->header('x-requested-with') ?? '') === 'xmlhttprequest'
            || $this->isApi();
    }

    /** A request to the REST API (/api/v1/…): stateless, authenticated by key, always JSON. */
    public function isApi(): bool
    {
        return str_contains($this->path() . '/', '/api/v1/');
    }

    /**
     * A page of the board inside another website (/embed/…): stateless and
     * always as a guest sees it. Browsers keep the cookies of a framed site
     * back anyway, and what a frame shows must never depend on who looks.
     */
    public function isEmbedded(): bool
    {
        return str_contains($this->path(), '/embed/');
    }

    /** The token of an "Authorization: Bearer …" header. */
    public function bearerToken(): ?string
    {
        $header = $this->header('authorization') ?? '';
        return preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) === 1 ? $m[1] : null;
    }

    /** Whether the client wants a bare HTML fragment (progressive enhancement). */
    public function wantsFragment(): bool
    {
        return $this->header('x-inferno-fragment') === '1';
    }

    public function isSecure(): bool
    {
        return $this->uri->getScheme() === 'https';
    }

    public function ip(): string
    {
        return Value::string($this->attributes['client_ip'] ?? $this->server['REMOTE_ADDR'] ?? null, '0.0.0.0');
    }

    public function userAgent(): string
    {
        return mb_substr($this->header('user-agent') ?? '', 0, 255);
    }

    /**
     * @param array<string, mixed> $server
     */
    private static function detectHttps(array $server): bool
    {
        $https = strtolower(Value::string($server['HTTPS'] ?? null));
        return ($https !== '' && $https !== 'off') || Value::int($server['SERVER_PORT'] ?? null) === 443;
    }

    /**
     * @return array<array-key, mixed> a JSON array has number keys
     */
    private static function decodeJson(string $content): array
    {
        if (trim($content) === '') {
            return [];
        }
        try {
            $decoded = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new Exception\BadRequestException('Malformed JSON body: ' . $e->getMessage(), previous: $e);
        }
        return is_array($decoded) ? $decoded : [];
    }
}
