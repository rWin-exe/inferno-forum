<?php

declare(strict_types=1);

namespace Inferno\Member;

use DateTimeImmutable;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\User\Birthday;
use Inferno\User\UserSummary;
use Time\Duration;

/**
 * Today's birthdays for the forum index. "Today" is the viewer's day, so a
 * list is cached per calendar date; a change to a birthday clears the dates
 * that are today somewhere on Earth.
 */
final readonly class Birthdays
{
    private const string CACHE_KEY = 'birthdays.';

    /** Names listed; the rest are counted. */
    public const int LIMIT = 20;

    public function __construct(
        private Connection $db,
        private Cache $cache,
        private Clock $clock,
    ) {
    }

    /**
     * Members in good standing whose birthday is on $today, by name.
     *
     * @param DateTimeImmutable $today now in the viewer's time zone
     * @return array{members: list<array{user: UserSummary, age: ?int}>, more: int}
     */
    public function on(DateTimeImmutable $today): array
    {
        $date = $today->format('Y-m-d');
        $data = $this->cache->remember(self::CACHE_KEY . $date, Duration::fromMinutes(10), function () use ($today): array {
            $year = (int) $today->format('Y');
            $month = (int) $today->format('n');
            $day = (int) $today->format('j');
            // In years without 29 February, those born on it celebrate on the 28th.
            $days = $month === 2 && $day === 28 && Birthday::celebrated(2, 29, $year) === [2, 28] ? [28, 29] : [$day];
            $where = 'u.birth_month = ? AND u.birth_day IN (' . implode(', ', array_fill(0, count($days), '?')) . ") AND u.state = 'valid' AND u.is_banned = 0";
            $params = [$month, ...$days];
            $rows = $this->db->select(
                "SELECT u.id, u.username, u.avatar_version, g.style, u.birth_day, u.birth_month, u.birth_year
                 FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id
                 WHERE {$where} ORDER BY u.username_key LIMIT " . (self::LIMIT + 1),
                $params,
            );
            $total = count($rows) > self::LIMIT ? (int) $this->db->scalar("SELECT COUNT(*) FROM users u WHERE {$where}", $params) : count($rows);
            return ['rows' => array_slice($rows, 0, self::LIMIT), 'total' => $total];
        });
        $members = [];
        foreach ($data['rows'] as $row) {
            $members[] = ['user' => UserSummary::fromRow($row), 'age' => Birthday::fromRow($row)?->ageOn($today)];
        }
        return ['members' => $members, 'more' => max(0, $data['total'] - count($members))];
    }

    /** After a birthday changed: the lists of the dates that are today somewhere. */
    public function forget(): void
    {
        $now = $this->clock->timestamp();
        foreach ([-1, 0, 1] as $offset) {
            $this->cache->delete(self::CACHE_KEY . gmdate('Y-m-d', $now + $offset * 86_400));
        }
    }
}
