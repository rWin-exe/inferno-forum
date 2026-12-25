<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Permission;

use Inferno\Permission\Permission;
use Inferno\Permission\PermissionCompiler;
use Inferno\Permission\PermissionValue;
use Inferno\Permission\Scope;
use PHPUnit\Framework\TestCase;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * The explanation follows the compiler's rules: for random forum trees,
 * groups and entries, what it says always equals the compiled bit.
 */
final class PermissionExplainTest extends TestCase
{
    public function testTheExplanationAlwaysAgreesWithTheCompiledRights(): void
    {
        $compiler = new PermissionCompiler();
        $values = [null, null, PermissionValue::Allow, PermissionValue::Deny, PermissionValue::Never];
        $permissions = [Permission::ViewNode, Permission::ViewThreads, Permission::PostReply, Permission::ModEditAny, Permission::ViewMemberList, Permission::AdminSettings];
        foreach (range(1, 60) as $seed) {
            $random = new Randomizer(new Xoshiro256StarStar($seed));
            // A tree of up to 8 forums, parents before children.
            $parents = [];
            foreach (range(1, $random->getInt(1, 8)) as $id) {
                $parents[$id] = $id === 1 ? 0 : $random->getInt(0, $id - 1);
            }
            $groups = range(1, $random->getInt(1, 3));
            $entries = [];
            foreach ($groups as $group) {
                foreach ([0, ...array_keys($parents)] as $node) {
                    foreach ($permissions as $permission) {
                        if ($node > 0 && $permission->scope() === Scope::Global) {
                            continue;
                        }
                        $value = $values[$random->getInt(0, count($values) - 1)];
                        if ($value !== null) {
                            $entries[] = ['group_id' => $group, 'node_id' => $node, 'permission' => $permission->value, 'value' => $value->value];
                        }
                    }
                }
            }
            $set = $compiler->compile($groups, $entries, $parents);
            foreach ($permissions as $permission) {
                if ($permission->scope() === Scope::Global) {
                    self::assertSame($set->has($permission), $compiler->explain($groups, $entries, $permission, [])->allowed, "seed {$seed}, {$permission->value}");
                    continue;
                }
                foreach (array_keys($parents) as $node) {
                    $path = [];
                    for ($id = $node; $id > 0; $id = $parents[$id]) {
                        array_unshift($path, $id);
                    }
                    self::assertSame($set->has($permission, $node), $compiler->explain($groups, $entries, $permission, $path)->allowed, "seed {$seed}, {$permission->value} in {$node}");
                }
            }
        }
    }

    public function testEachLevelShowsTheEntryAndWhatComesOfIt(): void
    {
        $entries = [
            ['group_id' => 2, 'node_id' => 0, 'permission' => Permission::PostReply->value, 'value' => PermissionValue::Allow->value],
            ['group_id' => 2, 'node_id' => 7, 'permission' => Permission::PostReply->value, 'value' => PermissionValue::Deny->value],
            ['group_id' => 5, 'node_id' => 0, 'permission' => Permission::PostReply->value, 'value' => PermissionValue::Allow->value],
            ['group_id' => 2, 'node_id' => 0, 'permission' => Permission::ViewNode->value, 'value' => PermissionValue::Allow->value],
        ];
        $trace = (new PermissionCompiler())->explain([2, 5], $entries, Permission::PostReply, [3, 7]);
        self::assertSame([
            ['node' => 0, 'own' => PermissionValue::Allow, 'result' => PermissionValue::Allow],
            ['node' => 3, 'own' => null, 'result' => PermissionValue::Allow],
            ['node' => 7, 'own' => PermissionValue::Deny, 'result' => null],
        ], $trace->steps[2]);
        // Group 5 still allows it: one group's Allow is enough.
        self::assertTrue($trace->allowed);
        self::assertSame([5], $trace->allowedBy());
    }
}
