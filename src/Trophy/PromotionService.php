<?php

declare(strict_types=1);

namespace Inferno\Trophy;

use Inferno\Admin\PrivilegeGuard;
use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\User\UserRepository;
use Inferno\Support\Logger;

/**
 * Automatic promotions: members who meet a promotion's criteria join its
 * group as a secondary group, and leave it again when they no longer do.
 *
 * - Promotions only lead into groups without staff, moderation or Admin CP
 *   permissions, checked again on every run, so a promotion can never hand
 *   out moderation or administration rights.
 * - What administrators decide stands: a member they take out of the group
 *   is not put back, and a member they put in by hand is not taken out.
 */
final readonly class PromotionService
{
    /** Members promoted or demoted per promotion and run. */
    private const int BATCH = 500;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private UserRepository $users,
        private PrivilegeGuard $privileges,
        private Logger $logger,
    ) {
    }

    /**
     * @return list<Promotion>
     */
    public function all(): array
    {
        return array_map(Promotion::fromRow(...), $this->db->select('SELECT * FROM promotions ORDER BY title, id'));
    }

    public function find(int $id): ?Promotion
    {
        $row = $this->db->first('SELECT * FROM promotions WHERE id = ?', [$id]);
        return $row === null ? null : Promotion::fromRow($row);
    }

    /**
     * Groups a promotion may lead into, id => title.
     *
     * @return array<int, string>
     */
    public function eligibleGroups(): array
    {
        return $this->privileges->ordinaryGroups();
    }

    public function save(?int $id, string $title, int $groupId, Criteria $criteria, bool $isActive): int
    {
        $values = ['title' => $title, 'group_id' => $groupId, 'is_active' => $isActive, ...$criteria->toRow(withTrophyPoints: true)];
        if ($id === null) {
            return $this->db->insert('promotions', $values + ['created_at' => $this->clock->timestamp()]);
        }
        $current = $this->find($id);
        $this->db->transaction(function (Connection $db) use ($id, $values, $current, $groupId): void {
            if ($current !== null && $current->groupId !== $groupId) {
                // A promotion that now leads elsewhere first takes back what it gave.
                $this->demoteAll($current);
            }
            $db->update('promotions', $values, ['id' => $id]);
        });
        return $id;
    }

    /** Deletes a promotion; members it promoted leave its group. */
    public function delete(Promotion $promotion): void
    {
        $this->db->transaction(function (Connection $db) use ($promotion): void {
            $this->demoteAll($promotion);
            $db->delete('promotions', ['id' => $promotion->id]);
        });
    }

    /**
     * Applies every active promotion. Returns how many members were promoted
     * or demoted.
     */
    public function run(): int
    {
        $eligible = $this->eligibleGroups();
        $now = $this->clock->timestamp();
        $changes = 0;
        foreach ($this->all() as $promotion) {
            if (!$promotion->isActive) {
                continue;
            }
            if (!isset($eligible[$promotion->groupId])) {
                $this->logger->warning("Promotion {$promotion->id} skipped: its group has staff permissions or no longer exists.");
                continue;
            }
            [$condition, $bindings] = $promotion->criteria->sql($now);
            $group = $promotion->groupId;

            // Newly qualified: not in the group yet, and never promoted by this promotion before.
            foreach ($this->db->column(
                "SELECT u.id FROM users u WHERE {$condition} AND u.primary_group_id <> ?
                 AND NOT EXISTS (SELECT 1 FROM user_group_members m WHERE m.user_id = u.id AND m.group_id = ?)
                 AND NOT EXISTS (SELECT 1 FROM user_promotions p WHERE p.user_id = u.id AND p.promotion_id = ?)
                 ORDER BY u.id LIMIT " . self::BATCH,
                [...$bindings, $group, $group, $promotion->id],
            ) as $userId) {
                $this->db->transaction(function (Connection $db) use ($userId, $promotion, $group, $now): void {
                    $this->users->addToGroup((int) $userId, $group);
                    // insertMany: the table has no id column to return.
                    $db->insertMany('user_promotions', [['user_id' => (int) $userId, 'promotion_id' => $promotion->id, 'promoted_at' => $now]]);
                });
                $changes++;
            }

            // No longer qualified: promoted by this promotion, but not meeting its criteria any more.
            foreach ($this->db->column(
                "SELECT p.user_id FROM user_promotions p WHERE p.promotion_id = ?
                 AND NOT EXISTS (SELECT 1 FROM users u WHERE u.id = p.user_id AND {$condition})
                 ORDER BY p.user_id LIMIT " . self::BATCH,
                [$promotion->id, ...$bindings],
            ) as $userId) {
                $this->db->transaction(function (Connection $db) use ($userId, $promotion, $group): void {
                    $this->removeGroup((int) $userId, $group);
                    $db->delete('user_promotions', ['user_id' => (int) $userId, 'promotion_id' => $promotion->id]);
                });
                $changes++;
            }
        }
        return $changes;
    }

    /**
     * Recent promotions, for the Admin CP.
     *
     * @return list<array<string, scalar|null>>
     */
    public function recent(int $limit = 30): array
    {
        return $this->db->select(
            'SELECT p.user_id, p.promoted_at, u.username, pr.title FROM user_promotions p
             INNER JOIN users u ON u.id = p.user_id INNER JOIN promotions pr ON pr.id = p.promotion_id
             ORDER BY p.promoted_at DESC, p.user_id DESC LIMIT ' . max(1, $limit),
        );
    }

    private function demoteAll(Promotion $promotion): void
    {
        foreach ($this->db->column('SELECT user_id FROM user_promotions WHERE promotion_id = ?', [$promotion->id]) as $userId) {
            $this->removeGroup((int) $userId, $promotion->groupId);
        }
        $this->db->delete('user_promotions', ['promotion_id' => $promotion->id]);
    }

    /** Takes the group away, unless another promotion of the member also leads into it. */
    private function removeGroup(int $userId, int $groupId): void
    {
        $alsoFrom = (int) $this->db->scalar(
            'SELECT COUNT(*) FROM user_promotions p INNER JOIN promotions pr ON pr.id = p.promotion_id WHERE p.user_id = ? AND pr.group_id = ?',
            [$userId, $groupId],
        );
        if ($alsoFrom <= 1) {
            $this->users->removeFromGroup($userId, $groupId);
        }
    }
}
