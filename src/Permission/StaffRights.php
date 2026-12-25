<?php

declare(strict_types=1);

namespace Inferno\Permission;

/**
 * The rights that make a member staff: moderating forums, handling reports,
 * warnings and bans, and administering the board.
 *
 * A board can require two-step verification for them. Until a member sets it
 * up, these rights wait; everything else the member may do stays as it is.
 * Using the board while it is closed is not among them, so a member whose
 * rights wait can still reach the page where two-step verification is set up.
 */
final class StaffRights
{
    private const array CATEGORIES = ['forum_mod', 'moderation', 'admin'];

    /** @var array{0: int, 1: int}|null */
    private static ?array $masks = null;

    /**
     * @return list<Permission>
     */
    public static function permissions(): array
    {
        return array_values(array_filter(
            Permission::cases(),
            static fn (Permission $p): bool => in_array($p->category(), self::CATEGORIES, true),
        ));
    }

    /** Whether the set grants a staff right, globally or in any forum. */
    public static function heldIn(PermissionSet $set): bool
    {
        [$global, $node] = self::masks();
        return ($set->globalMask & $global) !== 0
            || array_any($set->nodeMasks, static fn (int $mask): bool => ($mask & $node) !== 0);
    }

    /** The same permissions without any staff right. */
    public static function withheldFrom(PermissionSet $set): PermissionSet
    {
        [$global, $node] = self::masks();
        return new PermissionSet(
            $set->globalMask & ~$global,
            array_map(static fn (int $mask): int => $mask & ~$node, $set->nodeMasks),
        );
    }

    /**
     * @return array{0: int, 1: int} the staff rights among global and among forum permissions
     */
    private static function masks(): array
    {
        if (self::$masks === null) {
            [$global, $node] = [0, 0];
            foreach (self::permissions() as $permission) {
                if ($permission->scope() === Scope::Global) {
                    $global |= $permission->mask();
                } else {
                    $node |= $permission->mask();
                }
            }
            self::$masks = [$global, $node];
        }
        return self::$masks;
    }
}
