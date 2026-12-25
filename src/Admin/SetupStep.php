<?php

declare(strict_types=1);

namespace Inferno\Admin;

/** One step of the setup checklist. */
final readonly class SetupStep
{
    public function __construct(
        public string $key,
        /** The page it is done on, and the place on that page. */
        public string $route,
        public ?string $fragment,
        public bool $done,
        /** Done because an administrator said so, not because the board can tell. */
        public bool $byHand,
        public bool $canTick,
    ) {
    }
}
