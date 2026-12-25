<?php

declare(strict_types=1);

namespace Inferno\Http\Middleware;

use Inferno\Auth\Landing;
use Inferno\Http\Exception\BoardClosedException;
use Inferno\Http\Exception\HttpException;
use Inferno\Http\Exception\LoginRequiredException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Handler;
use Inferno\Http\JsonResponse;
use Inferno\Http\LocalUrl;
use Inferno\Http\Middleware;
use Inferno\Http\RedirectResponse;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\Translator;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Environment;
use Inferno\Routing\Router;
use Inferno\Session\Session;
use Inferno\Storage\StorageException;
use Inferno\Support\Logger;
use Inferno\Support\Value;
use Inferno\View\Engine;
use Inferno\View\Runtime;
use Override;
use Throwable;

/**
 * Turns exceptions into themed pages (or JSON for enhanced clients):
 * validation errors go back to the form with the submitted input, guests
 * hitting member-only pages are sent to sign in, HTTP errors get a styled
 * page with the full site chrome.
 */
final readonly class RenderErrors implements Middleware
{
    private const array NEVER_FLASH = ['password', 'password_confirmation', 'current_password', '_token', 'code', 'client_secret'];

    public function __construct(
        private Engine $view,
        private Router $router,
        private Translator $translator,
        private Logger $logger,
        private Environment $environment,
        private Clock $clock,
    ) {
    }

    #[Override]
    public function process(Request $request, Handler $next): Response
    {
        $session = $request->attribute('session');
        if ($session instanceof Session) {
            $this->view->setErrors(Value::stringMap($session->flashed('errors')));
            Runtime::setOldInput(Value::map($session->flashed('old')));
        }

        try {
            return $next->handle($request);
        } catch (ValidationException $e) {
            return $this->validationFailed($request, $e);
        } catch (LoginRequiredException $e) {
            if ($request->wantsJson()) {
                return new JsonResponse(['error' => $this->message($e), 'code' => $e->errorCode(), 'login' => $this->router->url('login')], 401);
            }
            if ($session instanceof Session && $request->isSafeMethod()) {
                $session->set(Landing::INTENDED, $request->target());
            }
            if ($session instanceof Session) {
                $session->flash('notice', $this->translator->get('auth.login_required'));
            }
            return new RedirectResponse($this->router->url('login'));
        } catch (BoardClosedException $e) {
            // Only a time still ahead is worth telling; one past stays unsaid.
            $reopensAt = $e->reopensAt !== null && $e->reopensAt > $this->clock->timestamp() ? $e->reopensAt : null;
            return $this->render($request, 503, $this->message($e), $e->headers, code: $e->errorCode(), view: 'errors/closed', data: ['reopensAt' => $reopensAt], json: [
                'reopens_at' => $reopensAt !== null ? gmdate(DATE_ATOM, $reopensAt) : null,
            ]);
        } catch (HttpException $e) {
            return $this->render($request, $e->status, $this->message($e), $e->headers, code: $e->errorCode(), data: ['ownMessage' => $e->phrase === null]);
        } catch (StorageException $e) {
            // The file store (a bucket) could not be reached: nothing the visitor did, worth trying again.
            $reference = bin2hex(random_bytes(4));
            $this->logger->error(sprintf('%s [%s]: %s', $e::class, $reference, $e->getMessage()), ['url' => $request->target()]);
            return $this->render($request, 503, $this->translator->get('errors.storage_unavailable'), ['Retry-After' => '30'], $reference, code: 'storage_unavailable');
        } catch (Throwable $e) {
            if ($this->environment->exposesErrors()) {
                throw $e;
            }
            $reference = bin2hex(random_bytes(4));
            $this->logger->error(sprintf('%s [%s]: %s', $e::class, $reference, $e->getMessage()), ['exception' => $e, 'url' => $request->target()]);
            return $this->render($request, 500, $this->translator->get('errors.server_error'), [], $reference, code: 'server_error');
        }
    }

    /** The visitor-facing message, in the visitor's language for standard errors. */
    private function message(HttpException $e): string
    {
        return $e->phrase !== null ? $this->translator->get($e->phrase, $e->phraseArgs) : $e->getMessage();
    }

    private function validationFailed(Request $request, ValidationException $e): Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse(['error' => $this->message($e), 'code' => $e->errorCode(), 'errors' => $e->errors], 422);
        }

        $session = $request->attribute('session');
        if ($session instanceof Session) {
            $session->flash('errors', $e->errors);
            $input = $e->input !== [] ? $e->input : $request->body;
            $session->flash('old', array_diff_key(
                array_filter($input, static fn (mixed $v): bool => is_scalar($v) || is_array($v)),
                array_flip(self::NEVER_FLASH),
            ));
        }
        return new RedirectResponse($this->backUrl($request) . ($e->anchor !== '' ? '#' . $e->anchor : ''));
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $data more for the view
     * @param array<string, mixed> $json more for JSON clients
     */
    private function render(Request $request, int $status, string $message, array $headers = [], ?string $reference = null, string $code = 'error', string $view = 'errors/error', array $data = [], array $json = []): Response
    {
        if ($request->wantsJson()) {
            $response = new JsonResponse(['error' => $message, 'code' => $code, 'reference' => $reference, ...$json], $status);
        } else {
            // Inside another website there is no header or footer to put around the message.
            $view = $request->isEmbedded() ? 'embed/message' : $view;
            try {
                $html = $this->view->render($view, ['status' => $status, 'message' => $message, 'reference' => $reference, ...$data]);
            } catch (Throwable $renderFailure) {
                $this->logger->error('Error page failed to render: ' . $renderFailure->getMessage(), ['exception' => $renderFailure]);
                $html = '<!doctype html><meta charset="utf-8"><title>Error ' . $status . '</title><h1>Error ' . $status . '</h1><p>'
                    . htmlspecialchars($message) . '</p>';
            }
            $response = new Response($html, $status);
        }
        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }

    /** Same-origin Referer, else the current URL (never an external site). */
    private function backUrl(Request $request): string
    {
        $referer = $request->header('referer');
        if ($referer !== null) {
            $parsed = \Uri\Rfc3986\Uri::parse($referer);
            if ($parsed !== null && $parsed->getHost() === $request->uri->getHost() && $parsed->getPort() === $request->uri->getPort()) {
                $query = $parsed->getQuery();
                $target = ($parsed->getPath() ?: '/') . ($query !== null && $query !== '' ? '?' . $query : '');
                // A path such as "//evil.example/x" would redirect off-site.
                if (LocalUrl::from($target, $request->directory) !== '') {
                    return $target;
                }
            }
        }
        return $request->target();
    }
}
