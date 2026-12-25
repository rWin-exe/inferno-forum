<?php

declare(strict_types=1);

namespace Inferno\Extension;

use RuntimeException;
use Throwable;

/** An extension could not be installed, updated, turned on or off, or uninstalled; nothing was changed. */
final class ExtensionException extends RuntimeException
{
    public function __construct(
        public readonly ExtensionProblem $problem,
        ?Throwable $previous = null,
    ) {
        parent::__construct($problem->key . ($problem->arguments !== [] ? ' ' . json_encode($problem->arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : ''), 0, $previous);
    }

    /**
     * @param array<string, string|int> $arguments
     */
    public static function because(string $key, array $arguments = [], ?Throwable $previous = null): self
    {
        return new self(new ExtensionProblem($key, $arguments), $previous);
    }
}
