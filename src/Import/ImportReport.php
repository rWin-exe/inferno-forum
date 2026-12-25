<?php

declare(strict_types=1);

namespace Inferno\Import;

/**
 * What an import did: how many of each thing it brought over, and what an
 * administrator should know about (renamed members, files left out).
 */
final class ImportReport
{
    /** @var array<string, int> */
    public private(set) array $counts = [];
    /** @var list<string> */
    public private(set) array $warnings = [];
    /** @var list<string> */
    public private(set) array $notes = [];

    public function count(string $what, int $by = 1): void
    {
        $this->counts[$what] = ($this->counts[$what] ?? 0) + $by;
    }

    public function warn(string $message): void
    {
        $this->warnings[] = $message;
    }

    public function note(string $message): void
    {
        $this->notes[] = $message;
    }
}
