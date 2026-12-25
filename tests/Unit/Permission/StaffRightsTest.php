<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Permission;

use Inferno\Permission\Permission;
use Inferno\Permission\PermissionSet;
use Inferno\Permission\StaffRights;
use PHPUnit\Framework\TestCase;

final class StaffRightsTest extends TestCase
{
    public function testStaffRightsAreModerationAndAdministration(): void
    {
        $rights = StaffRights::permissions();
        self::assertContains(Permission::AdminAccess, $rights);
        self::assertContains(Permission::ModHandleReports, $rights);
        self::assertContains(Permission::ModEditAny, $rights);
        // Members' own rights, and using a closed board, are not staff rights.
        self::assertNotContains(Permission::PostReply, $rights);
        self::assertNotContains(Permission::UseClosedBoard, $rights);
    }

    public function testWithholdingKeepsEveryOtherRight(): void
    {
        $global = Permission::ViewBoard->mask() | Permission::UseClosedBoard->mask() | Permission::AdminAccess->mask() | Permission::ModBanMembers->mask();
        $node = Permission::ViewNode->mask() | Permission::PostReply->mask() | Permission::ModLockThreads->mask();
        $set = new PermissionSet($global, [5 => $node, 6 => Permission::ViewNode->mask()]);
        self::assertTrue(StaffRights::heldIn($set));

        $withheld = StaffRights::withheldFrom($set);
        self::assertFalse(StaffRights::heldIn($withheld));
        self::assertTrue($withheld->has(Permission::ViewBoard));
        self::assertTrue($withheld->has(Permission::UseClosedBoard));
        self::assertFalse($withheld->has(Permission::AdminAccess));
        self::assertTrue($withheld->has(Permission::PostReply, 5));
        self::assertFalse($withheld->has(Permission::ModLockThreads, 5));
        self::assertTrue($withheld->has(Permission::ViewNode, 6));
    }

    public function testAForumModeratorAnywhereIsStaff(): void
    {
        self::assertTrue(StaffRights::heldIn(new PermissionSet(0, [9 => Permission::ModApprove->mask()])));
        self::assertFalse(StaffRights::heldIn(new PermissionSet(Permission::ViewBoard->mask(), [9 => Permission::PostThread->mask()])));
    }
}
