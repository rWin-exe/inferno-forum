<?php

declare(strict_types=1);

namespace Inferno\Warning;

/**
 * What reaching a number of warning points does: hold the member's new posts
 * for approval, or ban them; for some days, until lifted, or (holds only)
 * for as long as their points stay that high.
 */
final readonly class WarningStep
{
    public const array ACTIONS = ['hold', 'ban'];
    public const array DURATIONS = ['points', 'days', 'permanent'];

    public function __construct(
        public int $id,
        public int $points,
        /** hold or ban */
        public string $action,
        /** points, days or permanent */
        public string $duration,
        /** For the duration "days". */
        public int $days,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            points: (int) $row['points'],
            action: (string) $row['action'],
            duration: (string) $row['duration'],
            days: (int) $row['days'],
        );
    }

    public function isBan(): bool
    {
        return $this->action === 'ban';
    }

    /** A hold that lasts while the member's points stay at this step: nothing is stored, it is checked as they post. */
    public function whilePoints(): bool
    {
        return $this->duration === 'points';
    }

    /** Days the restriction lasts; 0 for until lifted (and for the length of the points). */
    public function lengthInDays(): int
    {
        return $this->duration === 'days' ? $this->days : 0;
    }

    /** The phrase that says what the step does, with the number of days as "days". */
    public function summaryKey(): string
    {
        return 'warnings.step_' . $this->action . '_' . $this->duration;
    }
}
