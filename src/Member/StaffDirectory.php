<?php

declare(strict_types=1);

namespace Inferno\Member;

use Inferno\Database\Connection;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Kernel\Clock;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\TitleLadder;
use Inferno\User\UserSummary;

use function Inferno\View\member_title;

/**
 * The team page: the staff groups by rank, and in each the members for
 * whom it is the highest-ranking staff group, so everyone is listed once.
 */
final readonly class StaffDirectory
{
    /** A safety net; real teams are far smaller. */
    private const int MAX_MEMBERS = 500;

    public function __construct(
        private Connection $db,
        private Settings $settings,
        private Clock $clock,
        private ContentTranslations $translations,
    ) {
    }

    /**
     * @return list<array{id: int, title: string, style: string, members: list<array{user: UserSummary, title: string, online: bool, allows_conversations: bool}>}>
     */
    public function groups(): array
    {
        $groups = [];
        foreach ($this->db->select('SELECT id, title, style FROM user_groups WHERE is_staff = 1 ORDER BY display_priority DESC, id') as $row) {
            $groups[(int) $row['id']] = ['id' => (int) $row['id'], 'title' => $this->translations->text(Translatable::Group, (int) $row['id'], 'title', (string) $row['title']), 'style' => (string) $row['style']];
        }
        if ($groups === []) {
            return [];
        }
        $members = $this->db->select(
            "SELECT u.id, u.username, u.avatar_version, g.style, u.primary_group_id, u.show_online, u.last_activity_at, u.allow_conversations,
                    u.custom_title, " . TitleLadder::SQL . " AS group_title
             FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id
             WHERE u.is_staff = 1 AND u.state = 'valid' AND u.is_banned = 0
             ORDER BY u.username_key LIMIT " . self::MAX_MEMBERS,
        );
        if ($members === []) {
            return [];
        }
        $secondary = [];
        foreach ($this->db->select(
            'SELECT m.user_id, m.group_id FROM user_group_members m INNER JOIN users u ON u.id = m.user_id WHERE u.is_staff = 1',
        ) as $row) {
            $secondary[(int) $row['user_id']][] = (int) $row['group_id'];
        }
        $rank = array_flip(array_keys($groups));
        $listed = [];
        $onlineSince = $this->clock->timestamp() - $this->settings->int(Setting::OnlineWindowMinutes) * 60;
        foreach ($members as $row) {
            $id = (int) $row['id'];
            $staffGroups = array_filter(
                [(int) $row['primary_group_id'], ...($secondary[$id] ?? [])],
                static fn (int $group): bool => isset($rank[$group]),
            );
            if ($staffGroups === []) {
                continue;
            }
            usort($staffGroups, static fn (int $a, int $b): int => $rank[$a] <=> $rank[$b]);
            $listed[$staffGroups[0]][] = [
                'user' => UserSummary::fromRow($row),
                'title' => member_title((string) $row['custom_title'], (string) $row['group_title']),
                // Members who hide their online status are listed, but not as online.
                'online' => (bool) $row['show_online'] && (int) $row['last_activity_at'] >= $onlineSince,
                'allows_conversations' => (bool) $row['allow_conversations'],
            ];
        }
        $result = [];
        foreach ($groups as $id => $group) {
            if (isset($listed[$id])) {
                $result[] = [...$group, 'members' => $listed[$id]];
            }
        }
        return $result;
    }
}
