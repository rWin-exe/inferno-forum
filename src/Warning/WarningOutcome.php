<?php

declare(strict_types=1);

namespace Inferno\Warning;

/** What giving a warning did: the member's points before and after, and the steps that restricted them. */
final readonly class WarningOutcome
{
    public function __construct(
        public int $warningId,
        public int $pointsBefore,
        public int $pointsAfter,
        /** @var list<WarningStep> */
        public array $steps,
    ) {
    }
}
