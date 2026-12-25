<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Http\Request;
use Inferno\Http\UploadedFile;
use Inferno\Kernel\Application;

/**
 * Browser-like client: keeps cookies, picks up the CSRF token from pages it
 * receives and sends it with state-changing requests.
 */
final class TestClient
{
    /** @var array<string, string> */
    public array $cookies = [];
    private string $csrfToken = '';
    private string $csrfCookie = '';

    /**
     * @param \Closure(): Application $factory
     */
    public function __construct(private readonly \Closure $factory)
    {
    }

    /**
     * @param array<string, string> $headers
     */
    public function get(string $uri, array $headers = []): TestResponse
    {
        return $this->send(Request::create('GET', $uri, [], $headers, $this->cookies));
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     * @param array<string, UploadedFile> $files
     */
    public function post(string $uri, array $data = [], array $headers = [], array $files = [], bool $withToken = true): TestResponse
    {
        if ($withToken) {
            $data['_token'] ??= $this->token();
        }
        return $this->send(Request::create('POST', $uri, $data, $headers, $this->cookies, files: $files));
    }

    /**
     * POST as the JavaScript client does (expects JSON back).
     *
     * @param array<string, mixed> $data
     */
    public function postJson(string $uri, array $data = [], array $files = []): TestResponse
    {
        return $this->post($uri, $data, ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'], $files);
    }

    /**
     * Any method with a JSON body, as API clients send it; no CSRF token.
     *
     * @param array<string, mixed>|null $json
     * @param array<string, string> $headers
     */
    public function json(string $method, string $uri, ?array $json = null, array $headers = []): TestResponse
    {
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        return $this->send(Request::create(
            $method,
            $uri,
            [],
            $headers,
            $this->cookies,
            content: $json !== null ? json_encode($json, JSON_THROW_ON_ERROR) : null,
        ));
    }

    public function follow(TestResponse $response, int $limit = 5): TestResponse
    {
        while ($response->response->isRedirect() && $limit-- > 0) {
            $response = $this->get($response->location());
        }
        return $response;
    }

    public function login(string $login, string $password, bool $remember = false): TestResponse
    {
        return $this->post('/login', ['login' => $login, 'password' => $password, 'remember' => $remember ? '1' : '']);
    }

    public function token(): string
    {
        $cookie = $this->cookies['inferno_csrf'] ?? '';
        if ($this->csrfToken === '' || $cookie !== $this->csrfCookie) {
            $this->get('/');
        }
        return $this->csrfToken;
    }

    private function send(Request $request): TestResponse
    {
        $app = ($this->factory)();
        $response = $app->handle(BoardDirectory::ask($request));
        $app->terminate();
        $outside = BoardDirectory::answer($response);
        if ($outside !== []) {
            throw new \PHPUnit\Framework\AssertionFailedError('Addresses outside of the board\'s directory on ' . $request->method . ' ' . $request->target() . ":\n- " . implode("\n- ", array_slice($outside, 0, 15)));
        }

        foreach ($response->cookies as $cookie) {
            if ($cookie->expires !== 0 && $cookie->expires < time()) {
                unset($this->cookies[$cookie->name]);
            } else {
                $this->cookies[$cookie->name] = $cookie->value;
            }
        }
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $response->content, $m) === 1) {
            $this->csrfToken = html_entity_decode($m[1]);
            $this->csrfCookie = $this->cookies['inferno_csrf'] ?? '';
        }
        // Every page a test renders is checked for broken ids, references and unnamed controls.
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/html') && $response->content !== '') {
            $problems = HtmlChecker::problems($response->content);
            if ($problems !== []) {
                throw new \PHPUnit\Framework\AssertionFailedError('HTML problems on ' . $request->method . ' ' . $request->target() . ":\n- " . implode("\n- ", array_slice($problems, 0, 15)));
            }
        }
        // Every answer of the REST API is held against its description.
        if ($request->isApi()) {
            $problems = ApiContract::problems($request->method, $request->path(), $request->body, $response->status, $response->body());
            if ($problems !== []) {
                throw new \PHPUnit\Framework\AssertionFailedError('The API description is wrong for ' . $request->method . ' ' . $request->target() . ":\n- " . implode("\n- ", array_slice($problems, 0, 15)));
            }
        }
        return new TestResponse($response, $app);
    }
}
