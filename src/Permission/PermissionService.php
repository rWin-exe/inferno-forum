<?php

declare(strict_types=1);

namespace Inferno\Permission;

use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Database\UniqueConstraintViolation;
use Inferno\Kernel\Clock;
use Inferno\Support\Value;
use Inferno\User\SystemGroup;
use Time\Duration;

/**
 * Persists permission entries and compiled group combinations.
 *
 * Every member points at a permission combination (their set of groups);
 * the compiled masks are stored on that row so loading a visitor's
 * permissions is part of the same query that loads the member.
 */
final class PermissionService
{
    private const string GUEST_CACHE_KEY = 'permissions.guest';
    private const string NEW_MEMBER_CACHE_KEY = 'permissions.new_member';

    public function __construct(
        private readonly Connection $db,
        private readonly Cache $cache,
        private readonly Clock $clock,
        private readonly PermissionCompiler $compiler = new PermissionCompiler(),
    ) {
    }

    /**
     * @param array<string, scalar|null> $row permission_combinations columns (global_mask, node_masks, version, id, group_key)
     */
    public function fromRow(array $row): PermissionSet
    {
        if (($row['version'] ?? '') !== Permission::definitionHash()) {
            return $this->rebuild((int) $row['id'], self::parseKey((string) $row['group_key']));
        }
        $nodeMasks = json_decode((string) ($row['node_masks'] ?? '{}'), true);
        return new PermissionSet((int) $row['global_mask'], Value::intMap($nodeMasks));
    }

    public function forGuests(): PermissionSet
    {
        $data = $this->cache->remember(self::GUEST_CACHE_KEY, Duration::fromSeconds(60), function (): array {
            $set = $this->load($this->combinationIdFor([SystemGroup::Guest->value]));
            return [$set->globalMask, $set->nodeMasks];
        });
        return new PermissionSet($data[0], $data[1]);
    }

    /** What someone may do right after signing up: the rights of the group every member is in. */
    public function forNewMembers(): PermissionSet
    {
        $data = $this->cache->remember(self::NEW_MEMBER_CACHE_KEY, Duration::fromSeconds(60), function (): array {
            $set = $this->load($this->combinationIdFor([SystemGroup::Registered->value]));
            return [$set->globalMask, $set->nodeMasks];
        });
        return new PermissionSet($data[0], $data[1]);
    }

    public function load(int $combinationId): PermissionSet
    {
        $row = $this->db->first('SELECT * FROM permission_combinations WHERE id = ?', [$combinationId]);
        return $row === null ? PermissionSet::none() : $this->fromRow($row);
    }

    /**
     * Finds (or creates and compiles) the combination for a set of groups.
     *
     * @param list<int> $groupIds
     */
    public function combinationIdFor(array $groupIds): int
    {
        $key = self::key($groupIds);
        $id = $this->db->scalar('SELECT id FROM permission_combinations WHERE group_key = ?', [$key]);
        if ($id !== null) {
            return (int) $id;
        }

        try {
            $id = $this->db->insert('permission_combinations', ['group_key' => $key, 'global_mask' => 0, 'node_masks' => '{}', 'version' => '']);
        } catch (UniqueConstraintViolation) {
            return (int) $this->db->scalar('SELECT id FROM permission_combinations WHERE group_key = ?', [$key]);
        }
        $this->rebuild($id, self::parseKey($key));
        return $id;
    }

    /**
     * Recompiles every combination. Call after changing entries, groups or the node tree.
     */
    public function rebuildAll(): void
    {
        foreach ($this->db->select('SELECT id, group_key FROM permission_combinations') as $row) {
            $this->rebuild((int) $row['id'], self::parseKey((string) $row['group_key']));
        }
        $this->cache->delete(self::GUEST_CACHE_KEY);
        $this->cache->delete(self::NEW_MEMBER_CACHE_KEY);
    }

    /**
     * The board-wide rights a set of groups has, or would have with one
     * group's board-wide entries replaced: to see before saving whether a
     * change takes rights away from someone.
     *
     * @param list<int> $groupIds
     * @param array<string, PermissionValue|null>|null $replacement permission => value for $replaceGroupId
     */
    public function globalRightsOf(array $groupIds, int $replaceGroupId = 0, ?array $replacement = null): PermissionSet
    {
        if ($groupIds === []) {
            return PermissionSet::none();
        }
        $entries = [];
        foreach ($this->db->select('SELECT group_id, permission, value FROM permission_entries WHERE node_id = 0 AND group_id IN (?)', [$groupIds]) as $row) {
            if ($replacement === null || (int) $row['group_id'] !== $replaceGroupId) {
                $entries[] = ['group_id' => (int) $row['group_id'], 'node_id' => 0, 'permission' => (string) $row['permission'], 'value' => (int) $row['value']];
            }
        }
        foreach ($replacement ?? [] as $permission => $value) {
            if ($value !== null) {
                $entries[] = ['group_id' => $replaceGroupId, 'node_id' => 0, 'permission' => $permission, 'value' => $value->value];
            }
        }
        return $this->compiler->compile(array_values(array_unique($groupIds)), $entries, []);
    }

    /**
     * @return array<string, PermissionValue> permission value => value
     */
    public function entries(int $groupId, int $nodeId = 0): array
    {
        $entries = [];
        foreach ($this->db->select('SELECT permission, value FROM permission_entries WHERE group_id = ? AND node_id = ?', [$groupId, $nodeId]) as $row) {
            $value = PermissionValue::tryFrom((int) $row['value']);
            if ($value !== null) {
                $entries[(string) $row['permission']] = $value;
            }
        }
        return $entries;
    }

    /**
     * What a group gets in a forum while it sets nothing there itself: the
     * value its board-wide entries and the parent forums pass down.
     *
     * @param list<int> $ancestorIds from the root down to the forum's direct parent
     * @return array<string, PermissionValue|null> forum permission => value (null = not granted)
     */
    public function inheritedEntries(int $groupId, array $ancestorIds): array
    {
        $byNode = [];
        foreach ($this->db->select('SELECT node_id, permission, value FROM permission_entries WHERE group_id = ? AND node_id IN (?)', [$groupId, [0, ...$ancestorIds]]) as $row) {
            $value = PermissionValue::tryFrom((int) $row['value']);
            if ($value !== null) {
                $byNode[(int) $row['node_id']][(string) $row['permission']] = $value;
            }
        }
        $inherited = [];
        foreach (Permission::inScope(Scope::Node) as $permission) {
            $value = $byNode[0][$permission->value] ?? null;
            foreach ($ancestorIds as $nodeId) {
                $value = PermissionCompiler::inherit($value, $byNode[$nodeId][$permission->value] ?? null);
            }
            // Revoke only means something in a forum; board-wide it grants nothing.
            $inherited[$permission->value] = $value === PermissionValue::Deny ? null : $value;
        }
        return $inherited;
    }

    /**
     * Replaces all entries of a group at one level (node 0 = global).
     *
     * @param array<string, PermissionValue|null> $values permission => value (null = inherit/unset)
     */
    public function saveEntries(int $groupId, int $nodeId, array $values): void
    {
        $this->db->transaction(function (Connection $db) use ($groupId, $nodeId, $values): void {
            $db->delete('permission_entries', ['group_id' => $groupId, 'node_id' => $nodeId]);
            $rows = [];
            foreach ($values as $permission => $value) {
                if ($value !== null && Permission::tryFrom($permission) !== null) {
                    $rows[] = ['group_id' => $groupId, 'node_id' => $nodeId, 'permission' => $permission, 'value' => $value->value];
                }
            }
            $db->insertMany('permission_entries', $rows);
        });
        $this->rebuildAll();
    }

    /**
     * @param list<int> $groupIds
     */
    private function rebuild(int $combinationId, array $groupIds): PermissionSet
    {
        $entries = $groupIds === [] ? [] : array_map(static fn (array $row): array => [
            'group_id' => (int) $row['group_id'],
            'node_id' => (int) $row['node_id'],
            'permission' => (string) $row['permission'],
            'value' => (int) $row['value'],
        ], $this->db->select(
            'SELECT group_id, node_id, permission, value FROM permission_entries WHERE group_id IN (?)',
            [$groupIds],
        ));
        $set = $this->compiler->compile($groupIds, $entries, $this->nodeParents());

        $this->db->update('permission_combinations', [
            'global_mask' => $set->globalMask,
            'node_masks' => json_encode((object) $set->nodeMasks, JSON_THROW_ON_ERROR),
            'version' => Permission::definitionHash(),
            'built_at' => $this->clock->timestamp(),
        ], ['id' => $combinationId]);

        return $set;
    }

    /**
     * Node id => parent id, ordered so that parents precede children.
     *
     * @return array<int, int>
     */
    private function nodeParents(): array
    {
        $children = [];
        foreach ($this->db->select('SELECT id, parent_id FROM nodes ORDER BY display_order, id') as $row) {
            $children[(int) $row['parent_id']][] = (int) $row['id'];
        }

        $ordered = [];
        $queue = [0];
        while ($queue !== []) {
            $parent = array_shift($queue);
            foreach ($children[$parent] ?? [] as $child) {
                if (!isset($ordered[$child])) {
                    $ordered[$child] = $parent;
                    $queue[] = $child;
                }
            }
        }
        return $ordered;
    }

    /**
     * @param list<int> $groupIds
     */
    public static function key(array $groupIds): string
    {
        $groupIds = array_values(array_unique(array_map(intval(...), $groupIds)));
        sort($groupIds);
        return implode(',', $groupIds);
    }

    /**
     * The groups a combination is made of.
     *
     * @return list<int>
     */
    public static function parseKey(string $key): array
    {
        return $key === '' ? [] : array_map(intval(...), explode(',', $key));
    }
}
