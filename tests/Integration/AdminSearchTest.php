<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;

final class AdminSearchTest extends ForumTestCase
{
    public function testSettingsPagesAndThingsAreFoundByName(): void
    {
        $this->createMember('Mirabelle');
        $admin = $this->adminClient();
        $admin->get('/admin')->assertOk()->assertSee('action="/admin/search"');

        // A setting by its label, linked to its field.
        $admin->get('/admin/search?q=automated')->assertOk()->assertSee('Check against automated sign-ups')->assertSee('/admin/settings#setting-registration_check');
        // …or by a word of its explanation.
        $admin->get('/admin/search?q=proof+of+work')->assertOk()->assertSee('Check against automated sign-ups');
        // A page of the Admin control panel, a member, a forum.
        $admin->get('/admin/search?q=webhook')->assertOk()->assertSee('href="/admin/webhooks"');
        $admin->get('/admin/search?q=mirab')->assertOk()->assertSee('Mirabelle')->assertSee('mirabelle@example.test');
        $admin->get('/admin/search?q=general')->assertOk()->assertSee('General Discussion')->assertSee('/admin/nodes/' . self::GENERAL . '/edit');
        // Texts lead to the list of texts.
        $admin->get('/admin/search?q=whats_new')->assertOk()->assertSee('/admin/phrases?q=whats_new');

        $admin->get('/admin/search?q=zzqxv')->assertOk()->assertSee('Nothing in the Admin control panel matches');
        // One place found, and asked to go: straight there.
        $member = (int) $this->scalar("SELECT id FROM users WHERE username = 'Mirabelle'");
        $admin->get('/admin/search?q=mirabelle&go=1')->assertRedirect("/admin/members/{$member}");
    }

    public function testEnglishWordsFindSettingsInGerman(): void
    {
        static::$db->execute("UPDATE users SET locale = 'de' WHERE id = 1");
        $this->adminClient()->get('/admin/search?q=automated')->assertOk()->assertSee('Prüfung gegen automatische Anmeldungen');
    }

    public function testOnlyWhatTheAdministratorMayOpenIsFound(): void
    {
        $this->createMember('Mirabelle');
        $group = static::$db->insert('user_groups', ['title' => 'Forum keepers', 'display_priority' => 10, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        $this->app()->container->get(PermissionService::class)->saveEntries($group, 0, ['admin.access' => PermissionValue::Allow, 'admin.nodes' => PermissionValue::Allow]);
        $keeper = $this->memberClient('Keeper');
        $this->app()->container->get(UserRepository::class)->setGroups((int) $this->scalar("SELECT id FROM users WHERE username = 'Keeper'"), SystemGroup::Registered->value, [$group]);

        $keeper->get('/admin/search?q=general')->assertOk()->assertSee('General Discussion');
        $keeper->get('/admin/search?q=mirab')->assertOk()->assertDontSee('Mirabelle');
        $keeper->get('/admin/search?q=automated')->assertOk()->assertDontSee('Check against automated sign-ups');
        $keeper->get('/admin/search?q=webhook')->assertOk()->assertDontSee('href="/admin/webhooks"');
        $this->memberClient('Mira')->get('/admin/search?q=general')->assertStatus(403);
    }
}
