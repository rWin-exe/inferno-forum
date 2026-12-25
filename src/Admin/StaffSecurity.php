<?php

declare(strict_types=1);

namespace Inferno\Admin;

use Inferno\Database\Connection;
use Inferno\Permission\PermissionService;
use Inferno\Permission\StaffRights;
use Inferno\User\UserSummary;

/**
 * Staff accounts without two-step verification, for the dashboard: before
 * the board requires it, to see who would be affected, and afterwards, to see
 * whose staff rights are waiting.
 */
final readonly class StaffSecurity
{
    public function __construct(
        private Connection $db,
        private PermissionService $permissions,
    ) {
    }

    /**
     * @return array{count: int, members: list<UserSummary>}
     */
    public function withoutTwoStep(int $limit = 10): array
    {
        // Few group combinations exist, and each knows its rights: no member is loaded to find them.
        $combinations = [];
        foreach ($this->db->select('SELECT id, group_key, global_mask, node_masks, version FROM permission_combinations') as $row) {
            if (StaffRights::heldIn($this->permissions->fromRow($row))) {
                $combinations[] = (int) $row['id'];
            }
        }
        if ($combinations === []) {
            return ['count' => 0, 'members' => []];
        }
        $where = "u.permission_combination_id IN (?) AND u.totp_enabled_at = 0 AND u.state = 'valid' AND u.is_banned = 0";
        $count = (int) $this->db->scalar("SELECT COUNT(*) FROM users u WHERE {$where}", [$combinations]);
        $rows = $count === 0 ? [] : $this->db->select(
            "SELECT u.id, u.username, u.avatar_version, g.style FROM users u LEFT JOIN user_groups g ON g.id = u.primary_group_id
             WHERE {$where} ORDER BY u.username LIMIT " . max(1, $limit),
            [$combinations],
        );
        return ['count' => $count, 'members' => array_map(static fn (array $row): UserSummary => UserSummary::fromRow($row), $rows)];
    }
}
