<?php

declare(strict_types=1);

namespace Inferno\Admin;

use Inferno\Database\Connection;
use Inferno\User\UserState;
use SortDirection;

/** Finds accounts for administrators: by name, former name or e-mail address, state and group, the newest first. */
final readonly class MemberSearch
{
    /** Banned is no state of an account, but one looks for it like for one. */
    public const string BANNED = 'banned';
    /** Nor is an address that e-mails come back from. */
    public const string UNREACHABLE = 'unreachable';

    public function __construct(private Connection $db)
    {
    }

    /** @return list<string> */
    public static function states(): array
    {
        return [...array_map(static fn (UserState $s): string => $s->value, UserState::cases()), self::BANNED, self::UNREACHABLE];
    }

    /**
     * @param string $search part of a name, a former name or an e-mail address
     * @param string $state one of states(), or '' for all
     * @param string $email a complete e-mail address, or '' for any
     * @param int $groupId only members of this group, whether it is their main one or not; 0 for all
     * @return array{total: int, members: list<array<string, scalar|null>>}
     */
    public function find(string $search, string $state, int $page, int $perPage, string $email = '', int $groupId = 0): array
    {
        $query = $this->db->table('users', 'u')
            ->select(
                'u.id', 'u.username', 'u.email', 'u.email_confirmed_at', 'u.email_unreachable_at', 'u.state', 'u.is_banned', 'u.is_staff', 'u.created_at', 'u.last_activity_at', 'u.message_count',
                'u.avatar_version', 'u.custom_title', 'u.primary_group_id', 'g.title AS group_title', 'g.style',
            )
            ->leftJoin('user_groups g', 'g.id = u.primary_group_id')
            // Former names count too: the team looks for who a member was as well as who they are.
            ->when($search !== '', static fn ($q) => $q->whereRaw(
                "u.username_key LIKE ? ESCAPE '!' OR u.email LIKE ? ESCAPE '!' OR u.id IN (SELECT c.user_id FROM username_changes c WHERE c.old_key LIKE ? ESCAPE '!')",
                array_fill(0, 3, '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)) . '%'),
            ))
            ->when($email !== '', static fn ($q) => $q->where('u.email', mb_strtolower(trim($email))))
            ->when($groupId !== 0, static fn ($q) => $q->whereRaw(
                'u.primary_group_id = ? OR u.id IN (SELECT m.user_id FROM user_group_members m WHERE m.group_id = ?)',
                [$groupId, $groupId],
            ))
            ->when(UserState::tryFrom($state) !== null, static fn ($q) => $q->where('u.state', $state))
            ->when($state === self::BANNED, static fn ($q) => $q->where('u.is_banned', true))
            ->when($state === self::UNREACHABLE, static fn ($q) => $q->whereRaw('u.email_unreachable_at > 0'));
        $total = $query->count();
        return ['total' => $total, 'members' => $query->orderBy('u.id', SortDirection::Descending)->page($page, $perPage, $total, 'u.id')];
    }

    /**
     * The groups members have besides their main one.
     *
     * @param list<int> $userIds
     * @return array<int, list<int>> by member
     */
    public function secondaryGroups(array $userIds): array
    {
        $groups = [];
        foreach ($userIds === [] ? [] : $this->db->select('SELECT user_id, group_id FROM user_group_members WHERE user_id IN (?) ORDER BY user_id, group_id', [$userIds]) as $row) {
            $groups[(int) $row['user_id']][] = (int) $row['group_id'];
        }
        return $groups;
    }
}
