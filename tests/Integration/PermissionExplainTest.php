<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;

final class PermissionExplainTest extends ForumTestCase
{
    public function testItSaysWhoAllowsWhatAndWhy(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/permissions/explain')->assertOk()->assertSee('Explain permissions')->assertDontSee('data-explain-verdict');

        // Guests may read but not reply in the general forum.
        $admin->get('/admin/permissions/explain?who=guest&node=' . self::GENERAL . '&permission=forum.post_reply')->assertOk()
            ->assertSee('data-explain-verdict="denied"')->assertSee('No group allows it.');
        $admin->get('/admin/permissions/explain?who=guest&node=' . self::GENERAL . '&permission=forum.view_threads')->assertOk()
            ->assertSee('data-explain-verdict="allowed"')->assertSee('Allowed by Guests.');

        $this->createMember('Mira');
        $admin->get('/admin/permissions/explain?who=member&member=Mira&node=' . self::GENERAL . '&permission=forum.post_reply')->assertOk()
            ->assertSee('data-explain-verdict="allowed"')->assertSee('Allowed by Registered.');

        // Never in the forum wins over the board-wide Allow.
        $service = $this->app()->container->get(PermissionService::class);
        $service->saveEntries(2, self::GENERAL, ['forum.post_reply' => PermissionValue::Never]);
        $service->rebuildAll();
        $page = $admin->get('/admin/permissions/explain?who=member&member=Mira&node=' . self::GENERAL . '&permission=forum.post_reply')->assertOk();
        $page->assertSee('data-explain-verdict="denied"')->assertSee('Registered set Never, which no other group can outweigh.');
        // And the compiled rights agree.
        $thread = $this->startThread($admin);
        $this->memberClient('Jonas')->post("/threads/{$thread}/reply", ['message' => 'May I reply here?'])->assertStatus(403);

        $admin->get('/admin/permissions/explain?who=member&member=Nobody&permission=forum.post_reply')->assertOk()->assertSee('There is no member called “Nobody”.');
    }

    public function testWhatHoldsAMemberBackBesidesTheEntries(): void
    {
        $this->createMember('Banned');
        static::$db->execute("UPDATE users SET is_banned = 1 WHERE username = 'Banned'");
        $this->adminClient()->get('/admin/permissions/explain?who=member&member=Banned&node=' . self::GENERAL . '&permission=forum.post_reply')->assertOk()
            ->assertSee('The member is banned and has the rights of guests.')->assertSee('data-explain-verdict="denied"');
    }

    public function testAllPermissionsOfAForumAtOnce(): void
    {
        $page = $this->adminClient()->get('/admin/permissions/explain?who=group&group=2&node=' . self::GENERAL)->assertOk();
        $page->assertSee('All permissions in “General Discussion”')->assertSee('permission=forum.post_reply');
        // Board-wide: the global rights too.
        $this->adminClient()->get('/admin/permissions/explain?who=group&group=2&node=0')->assertOk()->assertSee('All permissions board-wide')->assertSee('permission=admin.settings');
    }

    public function testOnlyThoseWhoManageGroupsMayLook(): void
    {
        $this->memberClient('Mira')->get('/admin/permissions/explain')->assertStatus(403);
    }
}
