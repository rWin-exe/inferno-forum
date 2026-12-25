<?php

declare(strict_types=1);

namespace Inferno\Statistics;

use DateTimeImmutable;
use DateTimeZone;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\I18n\Translator;
use Inferno\Kernel\Clock;
use Inferno\Support\Value;
use Inferno\View\IntlFormatters;
use Time\Duration;

/**
 * What the days of stats_daily say about a range of time: a series for each
 * measure, compared with the time before, and where the activity was.
 *
 * Ranges end with yesterday, as today is not over yet.
 */
final readonly class StatisticsReport
{
    /** Counting who and where goes through all posts of the range; the result is kept this long. */
    private const int KEEP_SECONDS = 3600;
    /** Up to so many months of history are shown by month, more by year. */
    private const int MONTHS = 24;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Translator $translator,
        private Cache $cache,
    ) {
    }

    /**
     * @return array{periods: non-empty-list<Period>, series: list<Series>, from: int, to: int, since: ?int}
     *         from and to are the first and last day, since the first day with a record (null without any)
     */
    public function build(StatisticsRange $range): array
    {
        $since = $this->db->scalar('SELECT MIN(stat_date) FROM stats_daily');
        $since = $since === null ? null : Period::day((int) $since);
        $yesterday = intdiv($this->clock->timestamp(), 86_400) - 1;
        $periods = $this->periods($range, $yesterday, $since ?? $yesterday);
        [$from, $to] = [$periods[0]->first, $periods[array_key_last($periods)]->last];
        $before = $this->before($range, $from, $to);

        $days = [];
        foreach ($this->db->select(
            'SELECT stat_date, registrations, threads, posts, reactions, active_members FROM stats_daily WHERE stat_date BETWEEN ? AND ?',
            [Period::date($before->first ?? $from), Period::date($to)],
        ) as $row) {
            $days[Period::day((int) $row['stat_date'])] = $row;
        }

        $series = [];
        foreach (Measure::cases() as $measure) {
            $total = self::sum($measure, $days, $from, $to) ?? 0.0;
            // Compared only with a time that was counted from its first day on.
            $earlier = $before !== null && $since !== null && $since <= $before->first ? self::sum($measure, $days, $before->first, $before->last) : null;
            $series[] = new Series(
                $measure,
                array_map(static fn (Period $period): ?float => self::sum($measure, $days, $period->first, $period->last), $periods),
                $total,
                match (true) {
                    $earlier === null => null,
                    $earlier > 0 => $total / $earlier - 1,
                    // From nothing to something is no share of anything.
                    default => $total > 0 ? null : 0.0,
                },
            );
        }
        return ['periods' => $periods, 'series' => $series, 'from' => $from, 'to' => $to, 'since' => $since];
    }

    /**
     * Where the posts of these days were written, and by whom, the most
     * first. Forums are listed with all there are, as not everybody who
     * reads the statistics may see each of them.
     *
     * @return array{forums: list<array{id: int, posts: int, threads: int}>, members: list<array{id: int, posts: int}>}
     */
    public function activity(int $from, int $to): array
    {
        $key = "statistics.activity.{$from}.{$to}";
        $kept = $this->cache->get($key);
        if (is_array($kept)) {
            return [
                'forums' => array_map(static fn (array $row): array => ['id' => Value::int($row['id'] ?? null), 'posts' => Value::int($row['posts'] ?? null), 'threads' => Value::int($row['threads'] ?? null)], self::rows($kept['forums'] ?? null)),
                'members' => array_map(static fn (array $row): array => ['id' => Value::int($row['id'] ?? null), 'posts' => Value::int($row['posts'] ?? null)], self::rows($kept['members'] ?? null)),
            ];
        }
        $between = [$from * 86_400, ($to + 1) * 86_400];
        $activity = [
            'forums' => array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'posts' => (int) $row['posts'], 'threads' => (int) $row['threads']], $this->db->select(
                "SELECT t.node_id AS id, COUNT(*) AS posts, SUM(CASE WHEN p.id = t.first_post_id THEN 1 ELSE 0 END) AS threads
                 FROM posts p INNER JOIN threads t ON t.id = p.thread_id
                 WHERE p.created_at >= ? AND p.created_at < ? AND p.state = 'visible' AND t.state = 'visible'
                 GROUP BY t.node_id ORDER BY posts DESC, t.node_id",
                $between,
            )),
            'members' => array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'posts' => (int) $row['posts']], $this->db->select(
                "SELECT p.user_id AS id, COUNT(*) AS posts FROM posts p
                 WHERE p.created_at >= ? AND p.created_at < ? AND p.state = 'visible' AND p.user_id > 0
                 GROUP BY p.user_id ORDER BY posts DESC, p.user_id LIMIT 10",
                $between,
            )),
        ];
        $this->cache->set($key, $activity, Duration::fromSeconds(self::KEEP_SECONDS));
        return $activity;
    }

    /** @return list<array<array-key, mixed>> */
    private static function rows(mixed $value): array
    {
        return array_values(array_filter(Value::array($value), is_array(...)));
    }

    /**
     * @return non-empty-list<Period>
     */
    private function periods(StatisticsRange $range, int $yesterday, int $since): array
    {
        [$year, $month] = self::parts($yesterday);
        [$firstYear, $firstMonth] = self::parts(min($since, $yesterday));
        $months = ($year - $firstYear) * 12 + $month - $firstMonth + 1;
        return match ($range) {
            StatisticsRange::Month => array_map(
                fn (int $day): Period => new Period($day, $day, $this->write($day, 'MMMd'), $this->write($day, 'yMMMd')),
                range($yesterday - 29, $yesterday),
            ),
            StatisticsRange::Quarter => array_map(
                fn (int $day): Period => new Period($day, $day + 6, $this->write($day, 'MMMd'), $this->write($day, 'MMMd') . ' – ' . $this->write($day + 6, 'yMMMd')),
                range($yesterday - 13 * 7 + 1, $yesterday, 7),
            ),
            StatisticsRange::Year => $this->calendar($yesterday, 'month', 12),
            StatisticsRange::All => $months <= self::MONTHS
                ? $this->calendar($yesterday, 'month', $months)
                : $this->calendar($yesterday, 'year', $year - $firstYear + 1),
        };
    }

    /**
     * The calendar months or years up to that day, the last one as far as
     * it has come.
     *
     * @param 'month'|'year' $unit
     * @return non-empty-list<Period>
     */
    private function calendar(int $yesterday, string $unit, int $count): array
    {
        $start = self::at($yesterday)->modify($unit === 'month' ? 'first day of this month' : 'first day of January this year');
        $periods = [];
        for ($i = max(1, $count) - 1; $i >= 0; $i--) {
            $first = intdiv($start->modify("-{$i} {$unit}")->getTimestamp(), 86_400);
            $end = intdiv($start->modify('+' . (1 - $i) . " {$unit}")->getTimestamp(), 86_400) - 1;
            $label = $this->write($first, $unit === 'month' ? 'yMMM' : 'y');
            $periods[] = new Period($first, min($end, $yesterday), $label, $label, $end > $yesterday);
        }
        return $periods;
    }

    /**
     * The days to compare with: as many before, or for the calendar months
     * the same days a year earlier; null for the whole time.
     */
    private function before(StatisticsRange $range, int $from, int $to): ?Period
    {
        return match ($range) {
            StatisticsRange::Year => new Period(
                intdiv(self::at($from)->modify('-1 year')->getTimestamp(), 86_400),
                intdiv(self::at($to)->modify('-1 year')->getTimestamp(), 86_400),
            ),
            StatisticsRange::All => null,
            default => new Period($from - ($to - $from + 1), $from - 1),
        };
    }

    /**
     * What these days brought together, or for an average the average of
     * the days it is known for; null when no day was recorded.
     *
     * @param array<int, array<string, scalar|null>> $days
     */
    private static function sum(Measure $measure, array $days, int $first, int $last): ?float
    {
        $values = [];
        for ($day = $first; $day <= $last; $day++) {
            if (isset($days[$day])) {
                $values[] = (int) $days[$day][$measure->value];
            }
        }
        if ($measure->isAverage()) {
            // Days from before the board kept count have none at all.
            $values = array_filter($values);
            return $values === [] ? null : array_sum($values) / count($values);
        }
        return $values === [] ? null : (float) array_sum($values);
    }

    /** @return array{int, int} year and month */
    private static function parts(int $day): array
    {
        return [(int) gmdate('Y', $day * 86_400), (int) gmdate('n', $day * 86_400)];
    }

    private static function at(int $day): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $day * 86_400);
    }

    private function write(int $day, string $skeleton): string
    {
        return IntlFormatters::skeleton($this->translator->locale(), $skeleton, 'y-MM-dd', new DateTimeZone('UTC'))->format($day * 86_400) ?: gmdate('Y-m-d', $day * 86_400);
    }
}
