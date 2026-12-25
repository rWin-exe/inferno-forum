<?php

declare(strict_types=1);

namespace Inferno\Http;

/**
 * Outgoing HTTP response. Deliberately mutable: middleware decorates the
 * response produced by the controller (headers, cookies) before sending.
 */
class Response
{
    public Headers $headers;

    /** @var array<string, Cookie> */
    public array $cookies = [];

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $content = '',
        public int $status = 200,
        array $headers = [],
    ) {
        $this->headers = new Headers($headers);
        if (!$this->headers->has('Content-Type')) {
            $this->headers->set('Content-Type', 'text/html; charset=UTF-8');
        }
    }

    public function withStatus(int $status): static
    {
        $this->status = $status;
        return $this;
    }

    public function withCookie(Cookie $cookie): static
    {
        $this->cookies[$cookie->name] = $cookie;
        return $this;
    }

    /** The body as one string. */
    public function body(): string
    {
        return $this->content;
    }

    /** Drops the body, keeping status and headers (an answer to HEAD). */
    public function clearBody(): void
    {
        $this->content = '';
    }

    public function isRedirect(): bool
    {
        return $this->status >= 300 && $this->status < 400 && $this->headers->has('Location');
    }

    public function send(bool $includeBody = true): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers->all() as $name => $values) {
                $replace = true;
                foreach ($values as $value) {
                    header("{$name}: {$value}", $replace);
                    $replace = false;
                }
            }
            foreach ($this->cookies as $cookie) {
                $cookie->send();
            }
        }

        if ($includeBody) {
            echo $this->content;
        }
    }
}
