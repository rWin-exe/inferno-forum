<?php

declare(strict_types=1);

namespace Inferno\User;

use DateTimeImmutable;

/**
 * A birthday a member chose to share: day and month, and the year only when
 * the member wants their age shown. Everything a member enters is shown, so
 * nothing is kept that nobody sees.
 */
final readonly class Birthday
{
    /** Oldest age the form accepts. */
    public const int OLDEST = 120;

    private function __construct(
        public int $day,
        public int $month,
        /** 0: no year, so no age is shown */
        public int $year,
    ) {
    }

    /**
     * @param array<string, scalar|null> $row users.birth_day, birth_month and birth_year
     */
    public static function fromRow(array $row): ?self
    {
        $day = (int) ($row['birth_day'] ?? 0);
        $month = (int) ($row['birth_month'] ?? 0);
        return $day > 0 && $month > 0 ? new self($day, $month, (int) ($row['birth_year'] ?? 0)) : null;
    }

    /**
     * Reads the form: empty day and month clear the birthday; the year is optional.
     *
     * @param DateTimeImmutable $today today in the member's time zone
     * @return self|string|null the birthday, null to clear it, or the phrase key of the mistake
     */
    public static function fromInput(string $day, string $month, string $year, DateTimeImmutable $today): self|string|null
    {
        $day = trim($day);
        $month = trim($month);
        $year = trim($year);
        if ($day === '' && $month === '') {
            return $year === '' ? null : 'account.birthday_incomplete';
        }
        if ($day === '' || $month === '' || preg_match('/^\d{1,2}$/', $day) !== 1 || preg_match('/^\d{1,2}$/', $month) !== 1) {
            return 'account.birthday_incomplete';
        }
        if ($year !== '' && preg_match('/^\d{4}$/', $year) !== 1) {
            return 'account.birthday_year_invalid';
        }
        [$d, $m, $y] = [(int) $day, (int) $month, (int) $year];
        // 2000 was a leap year: without a year, 29 February is a birthday like any other.
        if (!checkdate($m, $d, $y === 0 ? 2000 : $y)) {
            return 'account.birthday_invalid';
        }
        if ($y !== 0) {
            $thisYear = (int) $today->format('Y');
            $born = sprintf('%04d%02d%02d', $y, $m, $d);
            if ($y < $thisYear - self::OLDEST || $born > $today->format('Ymd')) {
                return 'account.birthday_year_invalid';
            }
        }
        return new self($d, $m, $y);
    }

    /** @return array{birth_day: int, birth_month: int, birth_year: int} */
    public static function columns(?self $birthday): array
    {
        return [
            'birth_day' => $birthday->day ?? 0,
            'birth_month' => $birthday->month ?? 0,
            'birth_year' => $birthday->year ?? 0,
        ];
    }

    /**
     * The day the birthday is celebrated in a year: 29 February moves to
     * 28 February in years without it.
     *
     * @return array{0: int, 1: int} month and day
     */
    public static function celebrated(int $month, int $day, int $year): array
    {
        return $month === 2 && $day === 29 && !checkdate(2, 29, $year) ? [2, 28] : [$month, $day];
    }

    /** The member's age on a day, or null without a year. */
    public function ageOn(DateTimeImmutable $today): ?int
    {
        if ($this->year === 0) {
            return null;
        }
        $year = (int) $today->format('Y');
        [$month, $day] = self::celebrated($this->month, $this->day, $year);
        $age = $year - $this->year;
        return (int) $today->format('md') < $month * 100 + $day ? $age - 1 : $age;
    }

    /** ISO 8601: 1990-03-14, or --03-14 without a year. */
    public function iso(): string
    {
        return ($this->year > 0 ? sprintf('%04d', $this->year) : '-') . sprintf('-%02d-%02d', $this->month, $this->day);
    }
}
