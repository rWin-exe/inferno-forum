<?php

declare(strict_types=1);

namespace Inferno\Permission;

/**
 * Resolves raw permission entries for a set of groups into a PermissionSet.
 *
 * Node permissions start from each group's global value and walk down the
 * node tree; at every node a group's own entry (Allow / Deny / Never)
 * replaces the inherited value, except that Never is sticky. The member's
 * groups are then combined: Never beats Allow beats nothing. A node is only
 * viewable when its parent is.
 *
 * explain() follows the same rules for one permission along one path, so
 * that the Admin control panel can show why a member may or may not do
 * something; a test keeps the two in step.
 */
final class PermissionCompiler
{
    /**
     * @param list<int> $groupIds
     * @param list<array{group_id: int, node_id: int, permission: string, value: int}> $entries
     * @param array<int, int> $parents node id => parent id, parents listed before children
     */
    public function compile(array $groupIds, array $entries, array $parents): PermissionSet
    {
        // [group][node][permission] => PermissionValue
        $table = [];
        foreach ($entries as $entry) {
            $permission = Permission::tryFrom($entry['permission']);
            $value = PermissionValue::tryFrom((int) $entry['value']);
            if ($permission !== null && $value !== null && in_array((int) $entry['group_id'], $groupIds, true)) {
                $table[(int) $entry['group_id']][(int) $entry['node_id']][$permission->value] = $value;
            }
        }

        $globalMask = 0;
        foreach (Permission::inScope(Scope::Global) as $permission) {
            if (self::combine(array_map(fn (int $g): ?PermissionValue => $table[$g][0][$permission->value] ?? null, $groupIds))) {
                $globalMask |= $permission->mask();
            }
        }

        $nodePermissions = Permission::inScope(Scope::Node);
        /** @var array<int, array<int, array<string, ?PermissionValue>>> $effective [group][node][perm] */
        $effective = [];
        foreach ($groupIds as $groupId) {
            $effective[$groupId][0] = [];
            foreach ($nodePermissions as $permission) {
                $effective[$groupId][0][$permission->value] = $table[$groupId][0][$permission->value] ?? null;
            }
        }

        $nodeMasks = [];
        foreach ($parents as $nodeId => $parentId) {
            $mask = 0;
            foreach ($nodePermissions as $permission) {
                $values = [];
                foreach ($groupIds as $groupId) {
                    $value = self::inherit(
                        $effective[$groupId][$parentId][$permission->value] ?? null,
                        $table[$groupId][$nodeId][$permission->value] ?? null,
                    );
                    $effective[$groupId][$nodeId][$permission->value] = $value;
                    $values[] = $value;
                }
                if (self::combine($values)) {
                    $mask |= $permission->mask();
                }
            }

            $parentVisible = $parentId === 0 || (($nodeMasks[$parentId] ?? 0) & Permission::ViewNode->mask()) !== 0;
            $nodeMasks[$nodeId] = $parentVisible ? $mask : 0;
        }

        return new PermissionSet($globalMask, $nodeMasks);
    }

    /**
     * How one permission comes out for the groups, board-wide ($path = [])
     * or in the last forum of $path, with every level on the way.
     *
     * @param list<int> $groupIds
     * @param list<array{group_id: int, node_id: int, permission: string, value: int}> $entries
     * @param list<int> $path forum ids from the top level down
     */
    public function explain(array $groupIds, array $entries, Permission $permission, array $path): PermissionTrace
    {
        $wanted = $permission->scope() === Scope::Node ? [$permission, Permission::ViewNode] : [$permission];
        // [group][node][permission] => PermissionValue
        $table = [];
        foreach ($entries as $entry) {
            $value = PermissionValue::tryFrom((int) $entry['value']);
            if ($value !== null && in_array((int) $entry['group_id'], $groupIds, true)
                && in_array($entry['permission'], array_column($wanted, 'value'), true)) {
                $table[(int) $entry['group_id']][(int) $entry['node_id']][$entry['permission']] = $value;
            }
        }

        $levels = $permission->scope() === Scope::Node ? [0, ...$path] : [0];
        $steps = [];
        $results = [];
        $hiddenBy = 0;
        $viewable = [];
        foreach ($groupIds as $groupId) {
            $value = null;
            $view = null;
            foreach ($levels as $index => $nodeId) {
                $own = $table[$groupId][$nodeId][$permission->value] ?? null;
                $value = $index === 0 ? $own : self::inherit($value, $own);
                $steps[$groupId][] = ['node' => $nodeId, 'own' => $own, 'result' => $value];
                if ($permission->scope() === Scope::Node) {
                    $ownView = $table[$groupId][$nodeId][Permission::ViewNode->value] ?? null;
                    $view = $index === 0 ? $ownView : self::inherit($view, $ownView);
                    if ($index > 0) {
                        $viewable[$nodeId][$groupId] = $view;
                    }
                }
            }
            $results[$groupId] = $value;
        }
        // A forum's rights count only when every forum above it may be viewed.
        foreach (array_slice($path, 0, -1) as $nodeId) {
            if (!self::combine(array_values($viewable[$nodeId] ?? []))) {
                $hiddenBy = $nodeId;
                break;
            }
        }
        $allowed = self::combine(array_values($results)) && $hiddenBy === 0;
        return new PermissionTrace($permission, $path, $steps, $results, $allowed, $hiddenBy);
    }

    /**
     * One group's value in a forum, from what the parent passes down and
     * the group's own entry there: Never sticks, no entry keeps the parent's
     * value, Revoke clears it, anything else replaces it.
     */
    public static function inherit(?PermissionValue $inherited, ?PermissionValue $own): ?PermissionValue
    {
        return match (true) {
            $inherited === PermissionValue::Never => PermissionValue::Never,
            $own === null => $inherited,
            $own === PermissionValue::Deny => null,
            default => $own,
        };
    }

    /**
     * What the member's groups give together: Never from any of them wins,
     * then Allow from any of them.
     *
     * @param list<?PermissionValue> $values one per group
     */
    public static function combine(array $values): bool
    {
        if (in_array(PermissionValue::Never, $values, true)) {
            return false;
        }
        return in_array(PermissionValue::Allow, $values, true);
    }
}
