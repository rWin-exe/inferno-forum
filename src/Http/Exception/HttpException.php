<?php

declare(strict_types=1);

namespace Inferno\Http\Exception;

use RuntimeException;
use Throwable;

/**
 * An exception that maps directly onto an HTTP status. Messages are
 * considered safe to show to the visitor.
 *
 * Standard messages carry a phrase key, so the error page shows them in the
 * visitor's language; the English message remains for logs and the CLI.
 *
 * Every error also has a code for programs ("insufficient_scope"): stable
 * across versions and languages, unlike the message. JSON error bodies carry
 * it; most errors take the one of their status, a few name themselves.
 */
class HttpException extends RuntimeException
{
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $phraseArgs
     */
    public function __construct(
        public readonly int $status,
        string $message = '',
        public readonly array $headers = [],
        ?Throwable $previous = null,
        public readonly ?string $phrase = null,
        public readonly array $phraseArgs = [],
        private readonly string $fixedCode = '',
    ) {
        parent::__construct($message, $status, $previous);
    }

    /** The stable code of this error, see docs/API.md. */
    public function errorCode(): string
    {
        return $this->fixedCode !== '' ? $this->fixedCode : self::codeForStatus($this->status);
    }

    /** The code of an error that names no code of its own. */
    public static function codeForStatus(int $status): string
    {
        return match ($status) {
            400 => 'bad_request',
            401 => 'unauthenticated',
            403 => 'forbidden',
            404 => 'not_found',
            405 => 'method_not_allowed',
            409 => 'conflict',
            413 => 'too_large',
            419 => 'session_expired',
            422 => 'invalid_input',
            429 => 'too_many_requests',
            503 => 'unavailable',
            default => $status >= 500 ? 'server_error' : 'error',
        };
    }
}
