<?php

declare(strict_types=1);

namespace Inferno\Website;

use RuntimeException;

/** A page that cannot get a thread. */
final class WebsiteException extends RuntimeException
{
    public function __construct(public readonly WebsiteProblem $problem)
    {
        parent::__construct($problem->kind);
    }

    /** @param array<string, string> $details */
    public static function because(string $kind, array $details = []): self
    {
        return new self(new WebsiteProblem($kind, $details));
    }
}
