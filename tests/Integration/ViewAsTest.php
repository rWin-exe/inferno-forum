<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;

final class ViewAsTest extends ForumTestCase
{
    public function testAnAdministratorLooksAtTheBoardAsGuestsSeeIt(): void
    {
        $admin = $this->adminClient();
        $thread = $this->startThread($admin, 'Team plans');
        $admin->post('/admin/view-as', ['group' => 'guest'])->assertRedirect('/');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'view_as_start'"));

        $home = $admin->get('/')->assertOk();
        $home->assertSee('You are looking at the board as Guests see it')->assertSee('href="/login');
        // Not the administrator's own pages.
        $admin->get('/admin')->assertRedirect('/login');
        $admin->get('/account')->assertRedirect('/login');

        // Nothing can be sent while looking, and reading leaves no trace.
        $views = (int) $this->scalar('SELECT view_count FROM threads WHERE id = ?', [$thread]);
        $admin->follow($admin->get("/threads/{$thread}"))->assertOk()->assertSee('Team plans');
        self::assertSame($views, (int) $this->scalar('SELECT view_count FROM threads WHERE id = ?', [$thread]));
        $admin->post("/threads/{$thread}/reply", ['message' => 'Sent while looking'])->assertStatus(403);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM posts WHERE message = 'Sent while looking'"));

        $admin->post('/view-as/stop')->assertRedirect('/admin/permissions/explain');
        $admin->get('/admin')->assertOk();
        $admin->get('/')->assertOk()->assertDontSee('You are looking at the board as');
    }

    public function testAGroupsRightsAreTheOnesInEffect(): void
    {
        $service = $this->app()->container->get(PermissionService::class);
        // Moderators may not see the general forum; the administrator (not a moderator) may.
        $service->saveEntries(4, self::GENERAL, ['forum.view' => PermissionValue::Never]);
        $service->rebuildAll();
        $admin = $this->adminClient();
        $admin->get('/forums/' . self::GENERAL)->assertRedirect();
        $admin->post('/admin/view-as', ['group' => '4'])->assertRedirect('/');
        $admin->get('/')->assertOk()->assertSee('You are looking at the board as Moderators see it')->assertDontSee('General Discussion');
        $admin->get('/forums/' . self::GENERAL)->assertStatus(404);
    }

    public function testOnlyThoseWhoManageGroupsMayLookAndOnlyWhileTheyMay(): void
    {
        $this->memberClient('Mira')->post('/admin/view-as', ['group' => 'guest'])->assertStatus(403);

        // A session that looks through a group stops counting once its owner may no longer manage groups.
        $admin = $this->adminClient();
        $admin->post('/admin/view-as', ['group' => 'guest'])->assertRedirect('/');
        static::$db->execute('UPDATE users SET primary_group_id = 2, permission_combination_id = 0 WHERE id = 1');
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $admin->get('/')->assertOk()->assertDontSee('You are looking at the board as');
    }
}
