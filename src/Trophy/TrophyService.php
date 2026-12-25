<?php

declare(strict_types=1);

namespace Inferno\Trophy;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Database\Connection;
use Inferno\Forum\PrefixStyle;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;

/**
 * Trophies: defined by administrators, earned automatically. Awarding runs
 * from cron with one query per trophy, whatever the size of the board. A
 * trophy, once earned, is kept. Members are alerted about new trophies,
 * except on a trophy's first run, which only recognises what members had
 * achieved before it existed.
 */
final readonly class TrophyService
{
    /** Awards per trophy and run; the rest follow on the next run. */
    private const int BATCH = 1000;
    private const int MAX_PER_RUN = 5000;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private AlertService $alerts,
        private ContentTranslations $translations,
    ) {
    }

    /**
     * @return list<Trophy> in display order
     */
    public function all(bool $activeOnly = false): array
    {
        return array_map($this->trophy(...), $this->db->select(
            'SELECT * FROM trophies' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY display_order, id',
        ));
    }

    public function find(int $id): ?Trophy
    {
        $row = $this->db->first('SELECT * FROM trophies WHERE id = ?', [$id]);
        return $row === null ? null : $this->trophy($row);
    }

    public function save(?int $id, string $title, string $description, int $points, string $icon, PrefixStyle $style, Criteria $criteria, bool $isActive, int $displayOrder): int
    {
        $values = [
            'title' => $title,
            'description' => $description,
            'points' => $points,
            'icon' => in_array($icon, Trophy::ICONS, true) ? $icon : 'trophy',
            'style' => $style->value,
            'is_active' => $isActive,
            'display_order' => $displayOrder,
            ...$criteria->toRow(withTrophyPoints: false),
        ];
        if ($id === null) {
            return $this->db->insert('trophies', $values + ['created_at' => $this->clock->timestamp()]);
        }
        $this->db->transaction(function (Connection $db) use ($id, $values): void {
            $db->update('trophies', $values, ['id' => $id]);
            // Points apply to everyone who has the trophy.
            $this->recountPoints(array_map(intval(...), $db->column('SELECT user_id FROM user_trophies WHERE trophy_id = ?', [$id])));
        });
        return $id;
    }

    /** Removes a trophy from everyone who had it. */
    public function delete(Trophy $trophy): void
    {
        $this->db->transaction(function (Connection $db) use ($trophy): void {
            $holders = array_map(intval(...), $db->column('SELECT user_id FROM user_trophies WHERE trophy_id = ?', [$trophy->id]));
            $db->delete('user_trophies', ['trophy_id' => $trophy->id]);
            $db->delete('trophies', ['id' => $trophy->id]);
            $this->translations->forget(Translatable::Trophy, [$trophy->id]);
            $db->execute("DELETE FROM alerts WHERE content_type = 'trophy' AND content_id = ?", [$trophy->id]);
            $this->recountPoints($holders);
        });
    }

    /**
     * Awards every active trophy to the members who meet its criteria and do
     * not have it yet. Returns the number of trophies awarded.
     */
    public function award(): int
    {
        $now = $this->clock->timestamp();
        $total = 0;
        foreach ($this->all(activeOnly: true) as $trophy) {
            [$condition, $bindings] = $trophy->criteria->sql($now);
            $quiet = $trophy->evaluatedAt === 0;
            $title = $this->translations->stored(Translatable::Trophy, $trophy->id, 'title', $trophy->title);
            $awarded = 0;
            do {
                $userIds = array_map(intval(...), $this->db->column(
                    "SELECT u.id FROM users u WHERE {$condition}
                     AND NOT EXISTS (SELECT 1 FROM user_trophies ut WHERE ut.user_id = u.id AND ut.trophy_id = ?)
                     ORDER BY u.id LIMIT " . self::BATCH,
                    [...$bindings, $trophy->id],
                ));
                if ($userIds === []) {
                    break;
                }
                $this->db->transaction(function (Connection $db) use ($userIds, $trophy, $title, $now, $quiet): void {
                    $db->insertMany('user_trophies', array_map(
                        static fn (int $userId): array => ['user_id' => $userId, 'trophy_id' => $trophy->id, 'awarded_at' => $now],
                        $userIds,
                    ));
                    $this->recountPoints($userIds);
                    if (!$quiet) {
                        foreach ($userIds as $userId) {
                            $this->alerts->send($userId, null, AlertType::Trophy, 'trophy', $trophy->id, ['title' => $title]);
                        }
                    }
                });
                $awarded += count($userIds);
            } while (count($userIds) === self::BATCH && $awarded < self::MAX_PER_RUN);
            if ($quiet) {
                $this->db->update('trophies', ['evaluated_at' => $now], ['id' => $trophy->id]);
            }
            $total += $awarded;
        }
        return $total;
    }

    /**
     * @return list<array{trophy: Trophy, awardedAt: int}> newest first
     */
    public function forUser(int $userId): array
    {
        return array_map(fn (array $row): array => ['trophy' => $this->trophy($row), 'awardedAt' => (int) $row['awarded_at']], $this->db->select(
            'SELECT t.*, ut.awarded_at FROM user_trophies ut INNER JOIN trophies t ON t.id = ut.trophy_id
             WHERE ut.user_id = ? ORDER BY ut.awarded_at DESC, t.display_order, t.id',
            [$userId],
        ));
    }

    /**
     * @return array<int, int> trophy id => members who have it
     */
    public function holderCounts(): array
    {
        return array_map(intval(...), $this->db->intPairs('SELECT trophy_id, COUNT(*) FROM user_trophies GROUP BY trophy_id'));
    }

    /**
     * Sets members' trophy points to the sum of their trophies' points; null
     * for every member (maintenance).
     *
     * @param list<int>|null $userIds
     */
    public function recountPoints(?array $userIds = null): void
    {
        $sql = 'UPDATE users SET trophy_points = COALESCE((SELECT SUM(t.points) FROM user_trophies ut
                INNER JOIN trophies t ON t.id = ut.trophy_id WHERE ut.user_id = users.id), 0)';
        if ($userIds === null) {
            $this->db->execute($sql);
            return;
        }
        foreach (array_chunk(array_values(array_unique($userIds)), 500) as $chunk) {
            $this->db->execute($sql . ' WHERE id IN (?)', [$chunk]);
        }
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function trophy(array $row): Trophy
    {
        return Trophy::fromRow($this->translations->row(Translatable::Trophy, $row));
    }
}
