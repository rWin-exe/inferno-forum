<?php

declare(strict_types=1);

namespace Inferno\Warning;

/**
 * A warning as the moderator gives it: a prepared reason (presetId), or one
 * of their own with its points and days, and the notes that go with it.
 */
final readonly class WarningInput
{
    public function __construct(
        /** 0 for a reason of the moderator's own. */
        public int $presetId = 0,
        public string $reason = '',
        public int $points = 0,
        /** 0 = never expires. */
        public int $days = 0,
        /** For the member; empty uses the preset's message. */
        public string $memberMessage = '',
        /** Only staff see it. */
        public string $staffNote = '',
        /** Shown under the post the warning is about. */
        public string $publicNote = '',
    ) {
    }
}
