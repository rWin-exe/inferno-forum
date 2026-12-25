<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Database\Connection;
use Inferno\Permission\PermissionService;

final class UserRepository
{
    private const string SELECT = 'SELECT u.*, g.style AS group_style, ' . TitleLadder::SQL . ' AS group_user_title
        FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id';

    public function __construct(
        private readonly Connection $db,
        private readonly PermissionService $permissions,
        private readonly UsernamePolicy $usernames,
    ) {
    }

    public function find(int $id): ?User
    {
        $row = $this->db->first(self::SELECT . ' WHERE u.id = ?', [$id]);
        return $row === null ? null : User::fromRow($row, $this->secondaryGroupIds($id));
    }

    /**
     * Loads a member together with their compiled permissions (one query
     * for member + permissions, one for secondary groups).
     */
    public function findWithPermissions(int $id): ?User
    {
        $row = $this->db->first(
            'SELECT u.*, g.style AS group_style, ' . TitleLadder::SQL . ' AS group_user_title,
                    pc.id AS pc_id, pc.group_key AS pc_group_key, pc.global_mask AS pc_global_mask,
                    pc.node_masks AS pc_node_masks, pc.version AS pc_version,
                    (SELECT COUNT(*) FROM conversation_participants cp
                     WHERE cp.user_id = u.id AND cp.is_unread = 1 AND cp.state = ?) AS conversations_unread
             FROM users u
             LEFT JOIN user_groups g ON g.id = u.primary_group_id
             LEFT JOIN permission_combinations pc ON pc.id = u.permission_combination_id
             WHERE u.id = ?',
            [\Inferno\Conversation\ParticipantState::Active->value, $id],
        );
        if ($row === null) {
            return null;
        }

        if ($row['pc_id'] === null) {
            $secondary = $this->secondaryGroupIds($id);
            $combination = $this->permissions->combinationIdFor([(int) $row['primary_group_id'], ...$secondary]);
            $this->db->update('users', ['permission_combination_id' => $combination], ['id' => $id]);
            $permissions = $this->permissions->load($combination);
        } else {
            $secondary = array_values(array_diff(PermissionService::parseKey((string) $row['pc_group_key']), [(int) $row['primary_group_id']]));
            $permissions = $this->permissions->fromRow([
                'id' => $row['pc_id'], 'group_key' => $row['pc_group_key'], 'global_mask' => $row['pc_global_mask'],
                'node_masks' => $row['pc_node_masks'], 'version' => $row['pc_version'],
            ]);
        }
        return User::fromRow($row, $secondary, $permissions);
    }

    /** Username (case/width-insensitive) or e-mail address. */
    public function findByLogin(string $login): ?User
    {
        $login = trim($login);
        $row = str_contains($login, '@')
            ? $this->db->first(self::SELECT . ' WHERE u.email = ?', [mb_strtolower($login)])
            : $this->db->first(self::SELECT . ' WHERE u.username_key = ?', [$this->usernames->key($login)]);
        return $row === null ? null : User::fromRow($row, $this->secondaryGroupIds((int) $row['id']));
    }

    public function findByUsername(string $username): ?User
    {
        $row = $this->db->first(self::SELECT . ' WHERE u.username_key = ?', [$this->usernames->key($username)]);
        return $row === null ? null : User::fromRow($row, $this->secondaryGroupIds((int) $row['id']));
    }

    public function skeletonTaken(string $username, int $exceptUserId = 0): bool
    {
        return $this->db->scalar(
            'SELECT 1 FROM users WHERE username_skeleton = ? AND id <> ?',
            [$this->usernames->skeleton($username), $exceptUserId],
        ) !== null;
    }

    public function emailTaken(string $email, int $exceptUserId = 0): bool
    {
        return $this->db->scalar('SELECT 1 FROM users WHERE email = ? AND id <> ?', [mb_strtolower(trim($email)), $exceptUserId]) !== null;
    }

    /**
     * @param list<int> $ids
     * @return array<int, UserSummary>
     */
    public function summaries(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $summaries = [];
        foreach ($this->db->select(
            'SELECT u.id, u.username, u.avatar_version, g.style FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id WHERE u.id IN (?)',
            [$ids],
        ) as $row) {
            $summaries[(int) $row['id']] = UserSummary::fromRow($row);
        }
        return $summaries;
    }

    /**
     * @return list<int>
     */
    public function secondaryGroupIds(int $userId): array
    {
        return array_map(intval(...), $this->db->column('SELECT group_id FROM user_group_members WHERE user_id = ? ORDER BY group_id', [$userId]));
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(int $id, array $values): void
    {
        $this->db->update('users', $values, ['id' => $id]);
    }

    /**
     * Sets primary and secondary groups and re-points the member at the
     * matching permission combination.
     *
     * @param list<int> $secondary
     */
    public function setGroups(int $userId, int $primaryGroupId, array $secondary): void
    {
        $secondary = array_values(array_diff(array_unique($secondary), [$primaryGroupId]));
        $this->db->transaction(function (Connection $db) use ($userId, $primaryGroupId, $secondary): void {
            $db->delete('user_group_members', ['user_id' => $userId]);
            $db->insertMany('user_group_members', array_map(
                static fn (int $g): array => ['user_id' => $userId, 'group_id' => $g],
                $secondary,
            ));
            $isStaff = (bool) $db->scalar(
                'SELECT MAX(is_staff) FROM user_groups WHERE id IN (?)',
                [[$primaryGroupId, ...$secondary]],
            );
            $db->update('users', [
                'primary_group_id' => $primaryGroupId,
                'is_staff' => $isStaff,
                'permission_combination_id' => $this->permissions->combinationIdFor([$primaryGroupId, ...$secondary]),
            ], ['id' => $userId]);
            // Whoever is in a group no longer waits to get in.
            $db->execute('DELETE FROM group_requests WHERE user_id = ? AND group_id IN (?)', [$userId, [$primaryGroupId, ...$secondary]]);
        });
    }

    /**
     * Adds a secondary group, leaving the member's other groups as they are.
     *
     * @return bool whether the member was not in the group before
     */
    public function addToGroup(int $userId, int $groupId): bool
    {
        return $this->changeGroups($userId, static fn (array $secondary): array => [...$secondary, $groupId], $groupId, false);
    }

    /**
     * Takes a secondary group away; the primary group stays.
     *
     * @return bool whether the member had it as a secondary group
     */
    public function removeFromGroup(int $userId, int $groupId): bool
    {
        return $this->changeGroups($userId, static fn (array $secondary): array => array_values(array_diff($secondary, [$groupId])), $groupId, true);
    }

    /**
     * Two changes at the same time (a member joins one group while a leader
     * of another accepts them) must not undo each other: the member's row is
     * locked before their groups are read.
     *
     * @param \Closure(list<int>): list<int> $change of the secondary groups
     * @param bool $has whether the member must have the group for the change to be made
     */
    private function changeGroups(int $userId, \Closure $change, int $groupId, bool $has): bool
    {
        return $this->db->transaction(function (Connection $db) use ($userId, $change, $groupId, $has): bool {
            $primary = $db->scalar('SELECT primary_group_id FROM users WHERE id = ?' . $db->dialect->lockRows(), [$userId]);
            if ($primary === null) {
                return false;
            }
            $secondary = $db->ints('SELECT group_id FROM user_group_members WHERE user_id = ? ORDER BY group_id' . $db->dialect->lockRows(), [$userId]);
            if ((int) $primary === $groupId || in_array($groupId, $secondary, true) !== $has) {
                return false;
            }
            $this->setGroups($userId, (int) $primary, $change($secondary));
            return true;
        });
    }
}
