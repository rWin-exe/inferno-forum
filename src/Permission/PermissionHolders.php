<?php

declare(strict_types=1);

namespace Inferno\Permission;

use Inferno\Database\Connection;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\UserSummary;

/**
 * The members who hold a right: who gets staff e-mails, and to whom a report
 * can be handed. Few group combinations exist and each knows its rights, so
 * no member is loaded to find them.
 *
 * Only active, unbanned accounts count, and staff rights that wait for
 * two-step verification do not count until it is set up. A member whose
 * combination was cleared (when a group is deleted) counts again from their
 * next visit.
 */
final readonly class PermissionHolders
{
    public function __construct(
        private Connection $db,
        private PermissionService $permissions,
        private Settings $settings,
    ) {
    }

    /**
     * @param Permission|list<Permission> $rights all of which the member must hold
     * @param int|null $nodeId the forum, for forum permissions (null: in any forum)
     * @return list<int>
     */
    public function userIds(Permission|array $rights, ?int $nodeId = null, int $limit = 500): array
    {
        [$where, $params] = $this->where($rights, $nodeId);
        if ($where === null) {
            return [];
        }
        return array_map(intval(...), $this->db->column("SELECT id FROM users u WHERE {$where} ORDER BY id LIMIT " . max(1, $limit), $params));
    }

    /**
     * The holders by name, for a list to choose from.
     *
     * @param Permission|list<Permission> $rights
     * @return list<UserSummary>
     */
    public function summaries(Permission|array $rights, ?int $nodeId = null, int $limit = 200): array
    {
        [$where, $params] = $this->where($rights, $nodeId);
        if ($where === null) {
            return [];
        }
        return array_map(UserSummary::fromRow(...), $this->db->select(
            "SELECT u.id, u.username, u.avatar_version, g.style FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id
             WHERE {$where} ORDER BY u.username LIMIT " . max(1, $limit),
            $params,
        ));
    }

    /**
     * Whether the member holds the rights, by the same rules.
     *
     * @param Permission|list<Permission> $rights
     */
    public function holds(int $userId, Permission|array $rights, ?int $nodeId = null): bool
    {
        return $this->among([$userId], $rights, $nodeId) !== [];
    }

    /**
     * Which of these members hold the rights, by the same rules.
     *
     * @param list<int> $userIds
     * @param Permission|list<Permission> $rights
     * @return list<int>
     */
    public function among(array $userIds, Permission|array $rights, ?int $nodeId = null): array
    {
        [$where, $params] = $userIds === [] ? [null, []] : $this->where($rights, $nodeId);
        return $where === null ? [] : $this->db->ints("SELECT u.id FROM users u WHERE {$where} AND u.id IN (?) ORDER BY u.id", [...$params, $userIds]);
    }

    /**
     * @param Permission|list<Permission> $rights
     * @return array{0: string|null, 1: list<mixed>}
     */
    private function where(Permission|array $rights, ?int $nodeId): array
    {
        $rights = $rights instanceof Permission ? [$rights] : $rights;
        $combinations = [];
        foreach ($this->sets() as $id => $set) {
            $held = array_all($rights, static fn (Permission $right): bool => $right->scope() === Scope::Node && $nodeId === null
                ? $set->hasInAnyNode($right)
                : $set->has($right, $nodeId));
            if ($held) {
                $combinations[] = $id;
            }
        }
        if ($combinations === []) {
            return [null, []];
        }
        $where = "u.permission_combination_id IN (?) AND u.state = 'valid' AND u.is_banned = 0";
        $staff = StaffRights::permissions();
        if ($this->settings->bool(Setting::StaffTwoStep) && array_any($rights, static fn (Permission $right): bool => in_array($right, $staff, true))) {
            $where .= ' AND u.totp_enabled_at > 0';
        }
        return [$where, [$combinations]];
    }

    /**
     * @return array<int, PermissionSet>
     */
    private function sets(): array
    {
        $sets = [];
        foreach ($this->db->select('SELECT id, group_key, global_mask, node_masks, version FROM permission_combinations') as $row) {
            $sets[(int) $row['id']] = $this->permissions->fromRow($row);
        }
        return $sets;
    }
}
