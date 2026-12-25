<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;

/**
 * The admin log records what changed, not only that something did: each
 * field with its value before and after, without secrets or e-mail
 * addresses, on a page of its own with filters.
 */
final class AdminLogTest extends ForumTestCase
{
    public function testSettingsChangesShowTheOldAndTheNewValue(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/settings', ['board_title' => 'Renamed Board'])->assertRedirect('/admin/settings');

        // Switches left out of the form were turned off: that is recorded as well.
        $changes = $this->changes('settings_update');
        self::assertSame(['field' => 'board_title', 'from' => 'Test Board', 'to' => 'Renamed Board'], $changes[0]);
        self::assertContains(['field' => 'push_notifications', 'from' => true, 'to' => false], $changes);
        $admin->get('/admin/log')->assertOk()->assertSee('Changed settings')->assertSee('Board title')->assertSee('Test Board')->assertSee('Renamed Board');

        // Saving the same values again is not a change.
        $admin->post('/admin/settings', ['board_title' => 'Renamed Board'])->assertRedirect('/admin/settings');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'settings_update'"));
    }

    public function testListsAreComparedEntryByEntryAndLineBreaksAreNoChange(): void
    {
        $admin = $this->adminClient();
        $form = ['board_title' => 'Listed Board', 'board_description' => "First line\r\nSecond line"];
        $admin->post('/admin/settings', $form)->assertRedirect('/admin/settings');
        self::assertSame("First line\nSecond line", $this->option('board_description'));

        // Browsers send line breaks as CRLF: the same text, or the same list
        // with stray spaces and blank lines, is saved as before and not logged.
        $admin->post('/admin/settings', [...$form, 'reserved_usernames' => "admin\r\nadministrator\r\n moderator \r\n\r\nstaff\r\nsupport\r\nsystem\r\nroot\r\nguest\r\n"])->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'settings_update'"));
        self::assertSame("admin\nadministrator\nmoderator\nstaff\nsupport\nsystem\nroot\nguest", $this->option('reserved_usernames'));

        // A list records what was removed and added, however short it is.
        $admin->post('/admin/settings', [...$form, 'reserved_usernames' => "admin\r\nadministrator\r\nmoderator\r\nstaff\r\nsupport\r\nsystem\r\nroot\r\nowner"])->assertRedirect();
        self::assertSame([['field' => 'reserved_usernames', 'from' => ['guest'], 'to' => ['owner'], 'excerpt' => true]], $this->changes('settings_update'));
        $admin->get('/admin/log')->assertOk()->assertSee('Reserved usernames')->assertSee('only what was removed and added');
    }

    public function testForumEditsAndPermissionsAreRecordedField_byField(): void
    {
        $admin = $this->adminClient();
        $node = $this->node(5);
        $admin->post('/admin/nodes/5/edit', [
            'title' => 'General chat', 'description' => (string) $node['description'], 'node_type' => 'forum', 'parent_id' => (string) $node['parent_id'],
            'display_order' => (string) $node['display_order'], 'icon' => (string) $node['icon'], 'link_url' => '', 'count_messages' => '1',
            'default_sort' => 'last_post', 'forum_mode' => 'discussions',
        ])->assertRedirect('/admin/nodes');

        $changes = $this->changes('node_update');
        self::assertContains(['field' => 'title', 'from' => 'General Discussion', 'to' => 'General chat'], $changes);
        self::assertContains(['field' => 'allow_posting', 'from' => true, 'to' => false], $changes);
        self::assertNotContains('parent', array_column($changes, 'field'), 'Unchanged fields are left out.');
        self::assertSame('General chat', $this->scalar("SELECT target_label FROM admin_log WHERE action = 'node_update'"));

        $admin->post('/admin/nodes/5/permissions', ['group' => 2, 'perm' => ['forum.view' => 3]])->assertRedirect();
        self::assertContains(['field' => 'forum.view', 'from' => 'inherit', 'to' => 'never'], $this->changes('node_permissions'));

        $page = $admin->get('/admin/log')->assertOk();
        $page->assertSee('Allow new threads and replies')->assertSee('View forum')->assertSee('Never')->assertSee('Inherit')->assertSee('Group: Registered');
    }

    public function testMemberChangesNeverKeepTheAddressOrThePassword(): void
    {
        $mira = $this->createMember('Mira', 'Member-password-1');
        $admin = $this->adminClient();
        $admin->post("/admin/members/{$mira->id}", [
            'username' => 'Mira', 'email' => 'mira.new@example.test', 'state' => 'valid', 'primary_group_id' => 2,
            'secondary_groups' => [4], 'custom_title' => 'Helper', 'password' => 'A-brand-new-password-9',
        ])->assertRedirect("/admin/members/{$mira->id}");

        $changes = array_column($this->changes('member_update'), null, 'field');
        self::assertSame(['email', 'custom_title', 'secondary_groups', 'password'], array_keys($changes));
        self::assertSame(['••••', '••••'], [$changes['email']['from'], $changes['email']['to']]);
        self::assertSame(['••••', '••••'], [$changes['password']['from'], $changes['password']['to']]);
        self::assertSame([[], ['Moderators']], [$changes['secondary_groups']['from'], $changes['secondary_groups']['to']]);
        $stored = (string) $this->scalar("SELECT changes FROM admin_log WHERE action = 'member_update'");
        self::assertStringNotContainsString('example.test', $stored);
        self::assertStringNotContainsString('brand-new', $stored);

        $admin->get('/admin/log?area=members')->assertOk()->assertSee('Mira')->assertSee('Additional groups')->assertSee('Moderators')->assertDontSee('mira.new@');
    }

    public function testWebhookAddressesAreShortenedToWhereTheyPoint(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/webhooks', ['url' => 'https://hooks.example.com/services/T0/secret-path-token', 'events' => ['thread.created'], 'is_active' => '1'], ['Referer' => 'http://localhost/admin/webhooks'])->assertOk();
        $id = (int) $this->scalar('SELECT id FROM webhooks');
        $admin->post("/admin/webhooks/{$id}", ['url' => 'https://hooks.example.com/services/T0/another-token', 'events' => ['thread.created', 'post.created'], 'is_active' => '1'])->assertRedirect();
        $admin->post("/admin/webhooks/{$id}/secret")->assertOk();

        $log = implode("\n", array_map(static fn (array $row): string => implode(' ', array_map(strval(...), $row)), static::$db->select("SELECT target_label, details, changes FROM admin_log WHERE action LIKE 'webhook%'")));
        self::assertStringNotContainsString('token', $log);
        self::assertStringContainsString('https://hooks.example.com/…', $log);
        self::assertContains(['field' => 'events', 'from' => 'thread.created', 'to' => 'thread.created,post.created'], $this->changes('webhook_update'));
        self::assertSame([['field' => 'secret', 'from' => '••••', 'to' => '••••']], $this->changes('webhook_secret'));
    }

    public function testTheLogFiltersByAreaAndAdministrator(): void
    {
        $this->createMember('Mira', 'Member-password-1');
        $admin = $this->adminClient();
        $admin->post('/admin/settings', ['board_title' => 'Filtered Board'])->assertRedirect();
        $admin->post('/admin/maintenance', ['closed' => '1', 'message' => '', 'duration' => 'none'])->assertRedirect();

        $admin->get('/admin/log')->assertOk()->assertSee('2 entries')->assertSee('Closed the board')->assertSee('Changed settings');
        $admin->get('/admin/log?area=board')->assertOk()->assertSee('2 entries');
        $admin->get('/admin/log?area=members')->assertOk()->assertSee('No entries match.');
        $admin->get('/admin/log?admin=Admin')->assertOk()->assertSee('2 entries');
        $admin->get('/admin/log?admin=Mira')->assertOk()->assertSee('No entries match.');
        $admin->get('/admin/log?admin=Nobody')->assertOk()->assertSee('No entries match.');
        $admin->get('/admin/log?area=nonsense')->assertOk()->assertSee('2 entries');
        $admin->get('/admin')->assertOk()->assertSee('href="/admin/log"');
    }

    public function testOnlyAdministratorsAllowedToReadLogsSeeThem(): void
    {
        $helper = $this->createMember('Helper', 'Member-pass-15-x');
        $group = static::$db->insert('user_groups', ['title' => 'Settings helpers', 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => true, 'created_at' => $this->clock->timestamp()]);
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries($group, 0, ['admin.access' => PermissionValue::Allow, 'admin.settings' => PermissionValue::Allow]);
        $this->app()->container->get(UserRepository::class)->setGroups($helper->id, SystemGroup::Registered->value, [$group]);
        $permissions->rebuildAll();
        $this->adminClient()->post('/admin/settings', ['board_title' => 'Secretly Renamed'])->assertRedirect();

        $client = $this->newClient();
        $client->login('Helper', 'Member-pass-15-x');
        $client->get('/admin/log')->assertStatus(403);
        $client->get('/admin')->assertOk()->assertDontSee('Changed settings')->assertDontSee('href="/admin/log"');
    }

    public function testErasingAnAccountTakesItsOldValuesOutOfTheLog(): void
    {
        $mira = $this->createMember('Mira', 'Member-password-1');
        $admin = $this->adminClient();
        $admin->post("/admin/members/{$mira->id}", [
            'username' => 'Mira Example', 'email' => 'mira@example.test', 'state' => 'valid', 'primary_group_id' => 2, 'custom_title' => 'Known by name',
        ])->assertRedirect();
        self::assertSame('Mira Example', $this->scalar("SELECT target_label FROM admin_log WHERE action = 'member_update'"));

        $admin->post("/admin/members/{$mira->id}/delete", ['confirm_username' => 'Mira Example'])->assertRedirect('/admin/members');

        $entry = $this->row("SELECT * FROM admin_log WHERE action = 'member_update'") ?? [];
        self::assertNull($entry['changes']);
        self::assertStringNotContainsString('Mira', (string) $entry['target_label']);
        $admin->get('/admin/log')->assertOk()->assertDontSee('Known by name')->assertDontSee('Mira Example');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function option(string $name): mixed
    {
        return json_decode((string) $this->scalar('SELECT value FROM options WHERE name = ?', [$name]), true);
    }

    private function changes(string $action): array
    {
        $changes = json_decode((string) $this->scalar('SELECT changes FROM admin_log WHERE action = ? ORDER BY id DESC LIMIT 1', [$action]), true);
        return is_array($changes) ? $changes : [];
    }
}
