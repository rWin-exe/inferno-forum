<?php

declare(strict_types=1);

namespace Inferno\Extension;

use RuntimeException;

/** An extension.json that is missing, unreadable or says something the board cannot use. */
final class InvalidManifest extends RuntimeException
{
    /**
     * @param list<string> $problems
     */
    public function __construct(public readonly string $id, public readonly array $problems, public readonly bool $missing = false)
    {
        parent::__construct("{$id}: " . implode(' ', $problems));
    }
}
