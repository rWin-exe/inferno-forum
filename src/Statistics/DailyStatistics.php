<?php

declare(strict_types=1);

namespace Inferno\Statistics;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\System\SystemState;

/**
 * How many members, threads, posts and reactions each day brought, kept in
 * a table of their own so that charts need not count everything again. Days
 * begin at midnight UTC.
 *
 * What was deleted or is waiting for approval does not count. The last days
 * are counted again with every run, so that posts approved a day later are
 * in; older days stay as they were, also when somebody deletes a thread
 * years later.
 */
final readonly class DailyStatistics
{
    /** Set once the days before the board counted are in. */
    private const string FILLED = 'statistics.filled';
    private const int RECOUNTED_DAYS = 3;
    /** Nobody had a forum before; what claims so has a broken date. */
    private const int EARLIEST = 631_152_000; // 1990

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private SystemState $state,
    ) {
    }

    /**
     * Counts the last days (cron); the first time, all days there have been.
     *
     * @return int days written
     */
    public function record(): int
    {
        $now = $this->clock->timestamp();
        $today = intdiv($now, 86_400);
        $written = $this->state->get(self::FILLED) === null ? $this->fill($today) : 0;
        $counts = $this->count(($today - self::RECOUNTED_DAYS + 1) * 86_400);
        for ($day = $today - self::RECOUNTED_DAYS + 1; $day <= $today; $day++) {
            // Who was active is only known while the day lasts.
            $active = $day === $today
                ? [Measure::ActiveMembers->value => (int) $this->db->scalar('SELECT COUNT(*) FROM users WHERE last_activity_at >= ?', [$today * 86_400])]
                : [];
            $this->db->upsert('stats_daily', ['stat_date' => Period::date($day), ...self::row($counts, $day), ...$active], ['stat_date']);
            $written++;
        }
        return $written;
    }

    /** Older posts came in, from an import: their days are counted with the next run. */
    public static function forget(Connection $db): void
    {
        $db->delete('system_state', ['name' => self::FILLED]);
    }

    /** Adds the days nobody counted: those before the board did, and those cron missed. */
    private function fill(int $today): int
    {
        $counts = $this->count(self::EARLIEST);
        $days = array_merge(...array_map(array_keys(...), array_values($counts)));
        $known = array_fill_keys($this->db->ints('SELECT stat_date FROM stats_daily'), true);
        $rows = [];
        for ($day = $days === [] ? $today : min($days); $day <= $today - self::RECOUNTED_DAYS; $day++) {
            if (!isset($known[Period::date($day)])) {
                $rows[] = ['stat_date' => Period::date($day), ...self::row($counts, $day)];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            $this->db->insertMany('stats_daily', $chunk);
        }
        $this->state->set(self::FILLED, (string) $this->clock->timestamp());
        return count($rows);
    }

    /**
     * Everything new since then, by day.
     *
     * @return array<string, array<int, int>> measure => day => count
     */
    private function count(int $since): array
    {
        $counts = [];
        foreach ([
            Measure::Registrations->value => 'users WHERE created_at >= ?',
            Measure::Threads->value => "threads WHERE created_at >= ? AND state = 'visible'",
            Measure::Posts->value => "posts WHERE created_at >= ? AND state = 'visible'",
            Measure::Reactions->value => 'post_reactions WHERE created_at >= ?',
        ] as $measure => $from) {
            $counts[$measure] = [];
            foreach ($this->db->select("SELECT created_at - created_at % 86400 AS day, COUNT(*) AS items FROM {$from} GROUP BY created_at - created_at % 86400", [$since]) as $row) {
                $counts[$measure][intdiv((int) $row['day'], 86_400)] = (int) $row['items'];
            }
        }
        return $counts;
    }

    /**
     * @param array<string, array<int, int>> $counts
     * @return array<string, int>
     */
    private static function row(array $counts, int $day): array
    {
        return array_map(static fn (array $days): int => $days[$day] ?? 0, $counts);
    }
}
