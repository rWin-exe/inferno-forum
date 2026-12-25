<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

final class AdminTest extends ForumTestCase
{
    public function testAdminPagesRender(): void
    {
        $admin = $this->adminClient();
        foreach (['/admin', '/admin/settings', '/admin/nodes', '/admin/nodes/create', '/admin/nodes/5/edit', '/admin/nodes/5/permissions',
            '/admin/groups', '/admin/groups/2/permissions', '/admin/members', '/admin/members/1', '/admin/tools'] as $path) {
            $admin->get($path)->assertOk();
        }
    }

    public function testNodePermissionsHideForumsFromAGroup(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->get('/forums/' . self::GENERAL)->assertRedirect('/forums/5/general-discussion');
        $this->adminClient()->post('/admin/nodes/5/permissions', ['group' => 2, 'perm' => ['forum.view' => 3]])->assertRedirect();
        $mira->get('/forums/5/general-discussion')->assertStatus(404);
        $mira->get('/')->assertOk()->assertDontSee('General Discussion');
    }

    public function testSettingsAreApplied(): void
    {
        $this->adminClient()->post('/admin/settings', ['board_title' => 'Renamed Board', 'registration_mode' => 'closed', 'threads_per_page' => '999'])->assertRedirect('/admin/settings');
        $this->newClient()->get('/')->assertSee('Renamed Board');
        $this->newClient()->get('/register')->assertSee('Registration is currently closed');
        self::assertSame('100', (string) json_decode((string) $this->scalar("SELECT value FROM options WHERE name = 'threads_per_page'")));
    }

    public function testBannedMembersLoseWritePermissions(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $miraId = (int) $this->scalar("SELECT id FROM users WHERE username = 'Mira'");
        $this->adminClient()->post("/admin/members/{$miraId}/ban", ['reason' => 'Spam', 'days' => '7'])->assertRedirect();
        $mira->get('/')->assertSee('Your account has been banned');
        $mira->postJson("/threads/{$thread}/reply", ['message' => 'still here?'])->assertStatus(403);
    }

    public function testRebuildToolsKeepDataIntact(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $this->reply($mira, $thread, 'counted');
        static::$db->update('threads', ['reply_count' => 99], ['id' => $thread]);
        static::$db->update('users', ['message_count' => 42], ['username' => 'Mira']);
        $admin = $this->adminClient();
        foreach (['threads', 'forums', 'members', 'search', 'permissions'] as $tool) {
            $admin->post('/admin/tools', ['tool' => $tool])->assertRedirect('/admin/tools');
        }
        self::assertSame(1, (int) $this->thread($thread)['reply_count']);
        self::assertSame(2, (int) $this->scalar("SELECT message_count FROM users WHERE username = 'Mira'"));
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM search_index'));
    }

    public function testAdministratorsCannotRemoveTheirOwnAdminAccess(): void
    {
        $this->adminClient()->post('/admin/groups/3/permissions', ['perm' => ['admin.access' => 0]])->assertRedirect();
        $this->adminClient()->get('/admin')->assertOk();
    }
}
