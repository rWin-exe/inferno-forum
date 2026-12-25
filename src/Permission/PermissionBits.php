<?php

declare(strict_types=1);

namespace Inferno\Permission;

/**
 * Where each permission sits in its scope's bit mask: its position among
 * the permissions of that scope, in the order they are declared. Worked out
 * once per process.
 *
 * @internal
 */
final class PermissionBits
{
    /** @var array<string, int>|null permission => bit */
    private static ?array $bits = null;

    public static function of(Permission $permission): int
    {
        if (self::$bits === null) {
            $bits = [];
            foreach ([Scope::Global, Scope::Node] as $scope) {
                foreach (Permission::inScope($scope) as $bit => $each) {
                    $bits[$each->value] = $bit;
                }
            }
            self::$bits = $bits;
        }
        return self::$bits[$permission->value];
    }
}
