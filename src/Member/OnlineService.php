<?php

declare(strict_types=1);

namespace Inferno\Member;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Value;
use Inferno\User\UserSummary;

/**
 * "Who's online" from the visitor_activity table.
 */
final readonly class OnlineService
{
    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private OnlineRecord $record,
    ) {
    }

    public function since(): int
    {
        return $this->clock->timestamp() - 60 * $this->settings->int(Setting::OnlineWindowMinutes);
    }

    /**
     * @return array{members: list<UserSummary>, member_count: int, guest_count: int, robot_count: int}
     */
    public function summary(int $limit = 40, bool $includeHidden = false): array
    {
        $since = $this->since();
        $counts = $this->db->first(
            'SELECT SUM(CASE WHEN user_id > 0 THEN 1 ELSE 0 END) AS members,
                    SUM(CASE WHEN user_id = 0 AND is_robot = 0 THEN 1 ELSE 0 END) AS guests,
                    SUM(CASE WHEN is_robot = 1 THEN 1 ELSE 0 END) AS robots
             FROM visitor_activity WHERE last_activity_at >= ?',
            [$since],
        ) ?? [];

        $rows = $this->db->select(
            'SELECT u.id, u.username, u.avatar_version, g.style FROM visitor_activity va
             INNER JOIN users u ON u.id = va.user_id
             LEFT JOIN user_groups g ON g.id = u.primary_group_id
             WHERE va.last_activity_at >= ? AND va.user_id > 0' . ($includeHidden ? '' : ' AND u.show_online = 1') . '
             ORDER BY va.last_activity_at DESC LIMIT ?',
            [$since, $limit],
        );

        $this->record->observe((int) ($counts['members'] ?? 0) + (int) ($counts['guests'] ?? 0));
        return [
            'members' => array_map(UserSummary::fromRow(...), $rows),
            'member_count' => (int) ($counts['members'] ?? 0),
            'guest_count' => (int) ($counts['guests'] ?? 0),
            'robot_count' => (int) ($counts['robots'] ?? 0),
        ];
    }

    /**
     * @return array{count: int, at: int}
     */
    public function record(): array
    {
        return $this->record->get();
    }

    /**
     * Who else is reading a thread, or is in a forum or one of its threads,
     * right now. Members who hide their online status are left out unless
     * $includeHidden; robots and the viewer ($exceptKey) are not counted.
     *
     * @param 'thread'|'forum' $place
     * @return array{members: list<UserSummary>, more: int, guest_count: int}
     */
    public function reading(string $place, int $id, string $exceptKey, bool $includeHidden, int $limit = 30): array
    {
        $column = match ($place) {
            'thread' => 'thread_id',
            'forum' => 'node_id',
        };
        // One query for members and guests together; only a crowd larger than it reads gets counted exactly.
        $cap = 100;
        $where = "va.{$column} = ? AND va.last_activity_at >= ? AND va.is_robot = 0"
            . ' AND va.visitor_key <> ?'
            . ' AND (va.user_id = 0 OR (u.id IS NOT NULL' . ($includeHidden ? '' : ' AND u.show_online = 1') . '))';
        $params = [$id, $this->since(), $exceptKey];
        $columns = 'SELECT va.user_id, u.id, u.username, u.avatar_version, g.style FROM visitor_activity va
             LEFT JOIN users u ON u.id = va.user_id
             LEFT JOIN user_groups g ON g.id = u.primary_group_id';
        $rows = $this->db->select("{$columns} WHERE {$where} ORDER BY va.last_activity_at DESC LIMIT " . ($cap + 1), $params);
        if (count($rows) <= $cap) {
            $members = array_values(array_filter($rows, static fn (array $r): bool => (int) $r['user_id'] > 0));
            $memberCount = count($members);
            $guests = count($rows) - $memberCount;
        } else {
            // A crowd: the most recent members on their own, then exact counts.
            $members = $this->db->select("{$columns} WHERE {$where} AND va.user_id > 0 ORDER BY va.last_activity_at DESC LIMIT " . $limit, $params);
            $counts = $this->db->first(
                "SELECT SUM(CASE WHEN va.user_id > 0 THEN 1 ELSE 0 END) AS members, SUM(CASE WHEN va.user_id = 0 THEN 1 ELSE 0 END) AS guests
                 FROM visitor_activity va LEFT JOIN users u ON u.id = va.user_id WHERE {$where}",
                $params,
            ) ?? [];
            $memberCount = (int) ($counts['members'] ?? 0);
            $guests = (int) ($counts['guests'] ?? 0);
        }
        return [
            'members' => array_map(UserSummary::fromRow(...), array_slice($members, 0, $limit)),
            'more' => max(0, $memberCount - $limit),
            'guest_count' => $guests,
        ];
    }

    /**
     * Detailed list for the online page.
     *
     * @param ''|'members'|'guests'|'robots' $kind only these ('' for everyone)
     * @return list<array{user: ?UserSummary, route: string, params: array<string, int>, last_activity_at: int, robot: string, ip: string}>
     */
    public function visitors(int $limit = 100, bool $includeHidden = false, string $kind = ''): array
    {
        $where = match ($kind) {
            'members' => ' AND va.user_id > 0',
            'guests' => ' AND va.user_id = 0 AND va.is_robot = 0',
            'robots' => ' AND va.is_robot = 1',
            '' => '',
        } . ($includeHidden ? '' : ' AND (va.user_id = 0 OR u.show_online = 1)');
        $rows = $this->db->select(
            'SELECT va.*, u.username, u.avatar_version, u.show_online, g.style FROM visitor_activity va
             LEFT JOIN users u ON u.id = va.user_id
             LEFT JOIN user_groups g ON g.id = u.primary_group_id
             WHERE va.last_activity_at >= ?' . $where . ' ORDER BY va.last_activity_at DESC LIMIT ?',
            [$this->since(), $limit],
        );
        $list = [];
        foreach ($rows as $row) {
            $isMember = (int) $row['user_id'] > 0;
            $list[] = [
                'user' => $isMember ? new UserSummary((int) $row['user_id'], (string) $row['username'], (int) $row['avatar_version'], (string) ($row['style'] ?? '')) : null,
                'route' => (string) $row['route'],
                'params' => Value::namedInts(json_decode((string) $row['route_params'], true)),
                'last_activity_at' => (int) $row['last_activity_at'],
                'robot' => (string) $row['robot_name'],
                'ip' => (string) $row['ip'],
            ];
        }
        return $list;
    }
}
