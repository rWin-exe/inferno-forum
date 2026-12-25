<?php

declare(strict_types=1);

namespace Inferno\Group;

use Inferno\Auth\Visitor;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Forum\MessageRenderer;
use Inferno\I18n\ContentTranslations;
use Inferno\I18n\Translatable;
use Inferno\Permission\Permission;
use Inferno\Support\Value;
use Inferno\User\TitleLadder;
use Inferno\User\User;
use Inferno\User\UserState;
use Inferno\User\UserSummary;
use Time\Duration;

use function Inferno\View\member_title;

/**
 * Reads the groups members see: the list of them, who leads them and who is
 * in them, and what waits for an answer.
 *
 * Internal groups have no page. Private ones appear to their members and
 * leaders, to whom they invited, and to whoever may manage members or
 * groups.
 */
final readonly class GroupDirectory
{
    private const string ANY_KEY = 'groups.any-public';

    public function __construct(
        private Connection $db,
        private Cache $cache,
        private MessageRenderer $renderer,
        private ContentTranslations $translations,
    ) {
    }

    public function find(int $id): ?Group
    {
        $row = $this->db->first('SELECT * FROM user_groups WHERE id = ?', [$id]);
        return $row === null ? null : $this->group($row);
    }

    /** Whether there is a groups page worth linking to (remembered, as every page asks). */
    public function anyPublic(): bool
    {
        return Value::bool($this->cache->remember(self::ANY_KEY, Duration::fromHours(1), fn (): bool => $this->db->scalar(
            'SELECT 1 FROM user_groups WHERE access IN (?) LIMIT 1',
            [GroupAccess::publicValues()],
        ) !== null));
    }

    public function forget(): void
    {
        $this->cache->delete(self::ANY_KEY);
    }

    /**
     * The groups this visitor sees, in the order the administrators gave them.
     *
     * @return list<Group>
     */
    public function visibleTo(Visitor $visitor): array
    {
        $groups = array_map($this->group(...), $this->db->select(
            'SELECT * FROM user_groups WHERE access <> ? ORDER BY display_priority DESC, title, id',
            [GroupAccess::Internal->value],
        ));
        $private = array_filter($groups, static fn (Group $group): bool => !$group->access->isPublic());
        if ($private === [] || self::managesAny($visitor)) {
            return $groups;
        }
        $concerned = $this->concernedWith($visitor, array_values(array_map(static fn (Group $group): int => $group->id, $private)));
        return array_values(array_filter($groups, static fn (Group $group): bool => $group->access->isPublic() || in_array($group->id, $concerned, true)));
    }

    public function canView(Visitor $visitor, Group $group): bool
    {
        return match (true) {
            $group->access->isPublic() => true,
            $group->access === GroupAccess::Internal => false,
            default => self::managesAny($visitor) || $this->concernedWith($visitor, [$group->id]) !== [],
        };
    }

    /**
     * Whether the list of members may be limited to the group: when the
     * visitor sees the group, or its members are known anyway because it can
     * be mentioned or belongs to the team.
     */
    public function canListMembers(Visitor $visitor, Group $group): bool
    {
        return $this->canView($visitor, $group)
            || ($group->access !== GroupAccess::Private && ($group->isStaff || $group->mentionName !== ''));
    }

    /**
     * How many active accounts are in each group, as main or additional group.
     *
     * @param list<int> $groupIds
     * @return array<int, int>
     */
    public function memberCounts(array $groupIds): array
    {
        $counts = array_fill_keys($groupIds, 0);
        if ($groupIds === []) {
            return $counts;
        }
        foreach ([
            'SELECT m.group_id, COUNT(*) AS n FROM user_group_members m INNER JOIN users u ON u.id = m.user_id WHERE m.group_id IN (?) AND u.state = ? GROUP BY m.group_id',
            'SELECT primary_group_id AS group_id, COUNT(*) AS n FROM users WHERE primary_group_id IN (?) AND state = ? GROUP BY primary_group_id',
        ] as $sql) {
            foreach ($this->db->select($sql, [$groupIds, UserState::Valid->value]) as $row) {
                $counts[(int) $row['group_id']] = ($counts[(int) $row['group_id']] ?? 0) + (int) $row['n'];
            }
        }
        return $counts;
    }

    /**
     * The members of a group by name; "main" for those whose main group it
     * is.
     *
     * @return list<array{user: UserSummary, title: string, main: bool}>
     */
    public function members(int $groupId, int $limit, int $offset): array
    {
        return array_map(static fn (array $row): array => [
            'user' => UserSummary::fromRow($row),
            'title' => member_title((string) $row['custom_title'], (string) $row['group_title']),
            'main' => (int) $row['primary_group_id'] === $groupId,
        ], $this->db->select(
            'SELECT u.id, u.username, u.avatar_version, u.primary_group_id, g.style, u.custom_title, ' . TitleLadder::SQL . ' AS group_title
             FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id
             WHERE u.state = ? AND (u.primary_group_id = ? OR EXISTS (SELECT 1 FROM user_group_members m WHERE m.user_id = u.id AND m.group_id = ?))
             ORDER BY u.username_key LIMIT ? OFFSET ?',
            [UserState::Valid->value, $groupId, $groupId, max(1, $limit), max(0, $offset)],
        ));
    }

    /**
     * Who leads the groups: active accounts by name.
     *
     * @param list<int> $groupIds
     * @return array<int, list<UserSummary>>
     */
    public function leaders(array $groupIds): array
    {
        $leaders = array_fill_keys($groupIds, []);
        if ($groupIds === []) {
            return $leaders;
        }
        foreach ($this->db->select(
            'SELECT l.group_id, u.id, u.username, u.avatar_version, g.style FROM group_leaders l INNER JOIN users u ON u.id = l.user_id LEFT JOIN user_groups g ON g.id = u.primary_group_id
             WHERE l.group_id IN (?) AND u.state = ? AND u.is_banned = ? ORDER BY u.username_key',
            [$groupIds, UserState::Valid->value, false],
        ) as $row) {
            $leaders[(int) $row['group_id']][] = UserSummary::fromRow($row);
        }
        return $leaders;
    }

    /**
     * Requests or invitations that wait for an answer, oldest first, with
     * what helps to decide. Accounts that cannot join at the moment (banned
     * or not active) are left out.
     *
     * @return list<array{user: UserSummary, note: string, at: int, messages: int, joined: int, by: UserSummary|null}>
     */
    public function waiting(int $groupId, RequestState $state, int $limit = 100): array
    {
        return array_map(static fn (array $row): array => [
            'user' => UserSummary::fromRow($row),
            'note' => (string) $row['note'],
            'at' => (int) $row['requested_at'],
            'messages' => (int) $row['message_count'],
            'joined' => (int) $row['created_at'],
            'by' => $row['by_id'] === null ? null : UserSummary::fromRow(['id' => $row['by_id'], 'username' => $row['by_username'], 'avatar_version' => $row['by_avatar'], 'style' => $row['by_style']]),
        ], $this->db->select(
            'SELECT u.id, u.username, u.avatar_version, g.style, u.message_count, u.created_at, r.note, r.created_at AS requested_at,
                    b.id AS by_id, b.username AS by_username, b.avatar_version AS by_avatar, bg.style AS by_style
             FROM group_requests r INNER JOIN users u ON u.id = r.user_id LEFT JOIN user_groups g ON g.id = u.primary_group_id
             LEFT JOIN users b ON b.id = r.actor_user_id LEFT JOIN user_groups bg ON bg.id = b.primary_group_id
             WHERE r.group_id = ? AND r.state = ? AND u.state = ? AND u.is_banned = ? ORDER BY r.created_at, r.user_id LIMIT ' . max(1, $limit),
            [$groupId, $state->value, UserState::Valid->value, false],
        ));
    }

    /**
     * How many requests wait in each group.
     *
     * @param list<int> $groupIds
     * @return array<int, int>
     */
    public function waitingCounts(array $groupIds): array
    {
        return $groupIds === [] ? [] : array_map(intval(...), $this->db->intPairs(
            'SELECT r.group_id, COUNT(*) FROM group_requests r INNER JOIN users u ON u.id = r.user_id
             WHERE r.group_id IN (?) AND r.state = ? AND u.state = ? AND u.is_banned = ? GROUP BY r.group_id',
            [$groupIds, RequestState::Requested->value, UserState::Valid->value, false],
        ));
    }

    /**
     * The groups of a member, by the order the administrators gave them:
     * all but private ones this visitor has nothing to do with.
     *
     * @return list<Group>
     */
    public function onProfile(Visitor $visitor, User $member): array
    {
        $groups = array_map($this->group(...), $this->db->select('SELECT * FROM user_groups WHERE id IN (?) ORDER BY display_priority DESC, title, id', [$member->groupIds]));
        $private = array_values(array_filter($groups, static fn (Group $group): bool => $group->access === GroupAccess::Private));
        if ($private === [] || self::managesAny($visitor)) {
            return $groups;
        }
        $concerned = $this->concernedWith($visitor, array_map(static fn (Group $group): int => $group->id, $private));
        return array_values(array_filter($groups, static fn (Group $group): bool => $group->access !== GroupAccess::Private || in_array($group->id, $concerned, true)));
    }

    /** The description's HTML, rendered again when the formatter changed since. */
    public function html(Group $group): string
    {
        if ($group->description === '' || $group->renderVersion === $this->renderer->version()) {
            return $group->description === '' ? '' : $group->descriptionHtml;
        }
        $columns = $this->describe($group->description);
        $html = (string) $columns['description_html'];
        if ($this->translations->isTranslated(Translatable::Group, $group->id, 'description')) {
            $this->translations->rendered(Translatable::Group, $group->id, 'description', $html, $columns['render_version']);
        } else {
            $this->db->update('user_groups', $columns, ['id' => $group->id]);
        }
        return $html;
    }

    /**
     * The columns that hold a group's description.
     *
     * @return array{description: string|null, description_html: string|null, render_version: int}
     */
    public function describe(string $markdown): array
    {
        $markdown = trim($markdown);
        return [
            'description' => $markdown !== '' ? $markdown : null,
            'description_html' => $markdown !== '' ? $this->renderer->render($markdown)->html : null,
            'render_version' => $this->renderer->version(),
        ];
    }

    /**
     * @param array<string, scalar|null> $row
     */
    private function group(array $row): Group
    {
        return Group::fromRow($this->translations->row(Translatable::Group, $row), (string) $row['title']);
    }

    /** Whether the visitor sees private groups without being concerned: who may put members into them does. */
    private static function managesAny(Visitor $visitor): bool
    {
        return $visitor->can(Permission::AdminMembers) || $visitor->can(Permission::AdminGroups);
    }

    /**
     * Those of the groups the visitor is in, leads or is invited to; none
     * while an administrator looks at the board as another group sees it.
     *
     * @param list<int> $groupIds
     * @return list<int>
     */
    private function concernedWith(Visitor $visitor, array $groupIds): array
    {
        if ($visitor->user === null || $visitor->viewingAs !== null || $groupIds === []) {
            return [];
        }
        return array_values(array_unique([
            ...array_values(array_intersect($groupIds, $visitor->user->groupIds)),
            ...$this->db->ints('SELECT group_id FROM group_leaders WHERE user_id = ? AND group_id IN (?)', [$visitor->id, $groupIds]),
            ...$this->db->ints('SELECT group_id FROM group_requests WHERE user_id = ? AND group_id IN (?) AND state = ?', [$visitor->id, $groupIds, RequestState::Invited->value]),
        ]));
    }
}
