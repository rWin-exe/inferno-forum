<?php

declare(strict_types=1);

namespace Inferno\Http;

use Inferno\Auth\Visitor;
use Inferno\Http\Exception\NotFoundException;
use Inferno\I18n\Translator;
use Inferno\Routing\Router;
use Inferno\Session\Session;
use Inferno\Validation\Validator;
use Inferno\Validation\ValidInput;
use Inferno\View\Engine;
use Inferno\View\Runtime;

/**
 * Convenience base for controllers. Dependencies specific to a controller
 * are constructor-injected; these helpers cover the ubiquitous services.
 */
abstract class Controller
{
    /**
     * @param array<string, mixed> $data
     */
    protected function render(string $template, array $data = [], int $status = 200): Response
    {
        return new Response(Runtime::container()->get(Engine::class)->render($template, $data), $status);
    }

    protected function redirect(string $url, int $status = 303): RedirectResponse
    {
        return new RedirectResponse($url, $status);
    }

    /**
     * @param array<string, scalar|null> $parameters
     * @param array<string, scalar|null> $query
     */
    protected function redirectTo(string $route, array $parameters = [], array $query = [], ?string $fragment = null): RedirectResponse
    {
        return new RedirectResponse($this->url($route, $parameters, $query, $fragment));
    }

    /**
     * @param array<string, scalar|null> $parameters
     * @param array<string, scalar|null> $query
     */
    protected function url(string $route, array $parameters = [], array $query = [], ?string $fragment = null): string
    {
        return Runtime::container()->get(Router::class)->url($route, $parameters, $query, $fragment);
    }

    protected function json(mixed $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status);
    }

    protected function flash(string $message, string $type = 'success'): void
    {
        $this->session()->flash('toast', ['type' => $type, 'message' => $message]);
    }

    protected function visitor(): Visitor
    {
        return Runtime::container()->get(Visitor::class);
    }

    protected function session(): Session
    {
        return Runtime::container()->get(Session::class);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected function t(string $key, array $arguments = []): string
    {
        return Runtime::container()->get(Translator::class)->get($key, $arguments);
    }

    /**
     * @param array<string, \Inferno\Validation\Field> $fields
     */
    protected function validate(Request $request, array $fields): ValidInput
    {
        return Validator::validate($request->body, $fields);
    }

    protected function notFound(): never
    {
        throw new NotFoundException();
    }

    /**
     * Redirect to a same-site path supplied by the client, else $fallback.
     */
    protected function safeRedirect(?string $target, string $fallback): RedirectResponse
    {
        return new RedirectResponse(LocalUrl::from($target ?? '', Runtime::address()->path) ?: $fallback);
    }

    /** A same-site path supplied by the client, to go or link back to; '' when it is anything else. */
    protected function safeReturn(string $target): string
    {
        return LocalUrl::from($target, Runtime::address()->path);
    }
}
