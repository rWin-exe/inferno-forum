<?php

declare(strict_types=1);

namespace Inferno\Statistics;

/** One measure over a range of time, ready to be drawn. */
final readonly class Series
{
    /** The top of the scale: a round number whose half is a whole one. */
    public int $top;

    /**
     * @param list<float|null> $values one for each period; null where nothing was recorded
     * @param float $total of the whole range (for an average, the average)
     * @param float|null $change against the time before, as a share (0.12 for 12 % more); null when that says nothing
     */
    public function __construct(
        public Measure $measure,
        public array $values,
        public float $total,
        public ?float $change,
    ) {
        $most = max(1.0, ...array_map(floatval(...), $values));
        $power = 10 ** (int) floor(log10($most));
        $top = 10 * $power;
        foreach ([2, 4, 6] as $step) {
            if ($most <= $step * $power) {
                $top = $step * $power;
                break;
            }
        }
        $this->top = (int) $top;
    }

    /** How high the column of a value is, in percent of the scale. */
    public function height(float $value): string
    {
        return round(100 * $value / $this->top, 2) . '%';
    }

    /** The position of the highest value, or null when all are zero or unknown. */
    public function peak(): ?int
    {
        $known = array_filter($this->values, static fn (?float $value): bool => $value !== null && $value > 0);
        return $known === [] ? null : (int) array_search(max($known), $known, true);
    }
}
