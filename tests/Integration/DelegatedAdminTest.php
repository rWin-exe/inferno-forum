<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Console\ConsoleApplication;
use Inferno\Console\Output;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;

/**
 * Delegated administration stays within its rights: staff groups and staff
 * members are for full administrators, nobody takes their own way back in
 * by a slip (and `admin:grant` helps boards where it happened anyway), and
 * moving a thread takes the right to move threads in the target forum.
 */
final class DelegatedAdminTest extends ForumTestCase
{
    private const string ERROR_FORUM = 'Choose a forum.';

    public function testDelegatedMemberManagersLeaveModeratorsAlone(): void
    {
        $manager = $this->delegate('Mira', ['admin.access', 'admin.members']);
        $this->memberClient('Mod Jonas');
        $jonas = $this->userId('Mod Jonas');
        static::$db->update('users', ['primary_group_id' => SystemGroup::Moderator->value], ['id' => $jonas]);
        $this->app()->container->get(UserRepository::class)->setGroups($jonas, SystemGroup::Moderator->value, []);
        $this->memberClient('Lea');
        $lea = $this->userId('Lea');
        $hash = (string) $this->scalar('SELECT password_hash FROM users WHERE id = ?', [$jonas]);

        // A moderator's account (password, address, groups) is off limits…
        $manager->post("/admin/members/{$jonas}", $this->memberForm('Mod Jonas', primary: SystemGroup::Moderator->value, password: 'Taken-over-pass-1'))->assertStatus(403);
        self::assertSame($hash, (string) $this->scalar('SELECT password_hash FROM users WHERE id = ?', [$jonas]));
        // …and so is making someone a moderator.
        $manager->post("/admin/members/{$lea}", $this->memberForm('Lea', secondary: [SystemGroup::Moderator->value]))->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$lea, SystemGroup::Moderator->value]));
        // Ordinary members are managed as before.
        $manager->post("/admin/members/{$lea}", $this->memberForm('Lea', title: 'Helpful'))->assertRedirect("/admin/members/{$lea}");
        self::assertSame('Helpful', $this->scalar('SELECT custom_title FROM users WHERE id = ?', [$lea]));
    }

    public function testDelegatedGroupManagersLeaveStaffGroupsAndRightsAlone(): void
    {
        $manager = $this->delegate('Mira', ['admin.access', 'admin.groups']);
        $moderators = SystemGroup::Moderator->value;
        $title = (string) $this->scalar('SELECT title FROM user_groups WHERE id = ?', [$moderators]);

        $manager->post("/admin/groups/{$moderators}/edit", ['title' => 'Friends', 'is_staff' => '1'])->assertStatus(403);
        $manager->post("/admin/groups/{$moderators}/delete")->assertStatus(403);
        $manager->post("/admin/groups/{$moderators}/permissions", ['perm' => ['general.view' => 1]])->assertStatus(403);
        self::assertSame($title, $this->scalar('SELECT title FROM user_groups WHERE id = ?', [$moderators]));

        // An ordinary group cannot become a staff group, nor get staff rights, globally or in a forum.
        $manager->post('/admin/groups/create', ['title' => 'Team two', 'is_staff' => '1'])->assertStatus(403);
        $manager->post('/admin/groups/create', ['title' => 'Readers'])->assertRedirect();
        $readers = (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Readers'");
        $manager->post("/admin/groups/{$readers}/edit", ['title' => 'Readers', 'is_staff' => '1'])->assertStatus(403);
        $manager->post("/admin/groups/{$readers}/permissions", ['perm' => ['general.view' => 1, 'moderation.reports' => 1]])->assertStatus(403);
        $manager->post('/admin/nodes/' . self::GENERAL . "/permissions?group={$readers}", ['group' => (string) $readers, 'perm' => ['forum.view' => 1, 'forum_mod.delete_any' => 1]])->assertStatus(403);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM permission_entries WHERE group_id = ? AND (permission LIKE 'moderation.%' OR permission LIKE 'forum_mod.%')", [$readers]));
        self::assertFalse((bool) $this->scalar('SELECT is_staff FROM user_groups WHERE id = ?', [$readers]));

        // Ordinary rights for ordinary groups are fine.
        $manager->post("/admin/groups/{$readers}/permissions", ['perm' => ['general.view' => 1, 'general.search' => 1]])->assertRedirect("/admin/groups/{$readers}/permissions");
        $manager->post('/admin/nodes/' . self::GENERAL . "/permissions?group={$readers}", ['group' => (string) $readers, 'perm' => ['forum.view' => 1]])->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT value FROM permission_entries WHERE group_id = ? AND node_id = ? AND permission = 'forum.view'", [$readers, self::GENERAL]));
    }

    public function testAdministratorsCannotLockThemselvesOut(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/groups/create', ['title' => 'Helpers'])->assertRedirect();
        $helpers = (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Helpers'");
        $this->app()->container->get(UserRepository::class)->setGroups(1, SystemGroup::Administrator->value, [$helpers]);

        // "Never" on a group of their own would take the Admin control panel away from them too.
        $admin->post("/admin/groups/{$helpers}/permissions", ['perm' => ['general.view' => 1, 'admin.access' => 3]])->assertRedirect("/admin/groups/{$helpers}/permissions");
        $admin->get("/admin/groups/{$helpers}/permissions")->assertSee('That would take away your own access to the Admin control panel');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM permission_entries WHERE group_id = ? AND permission = 'admin.access'", [$helpers]));

        // Leaving the Administrators group on their own edit page as well.
        $admin->post('/admin/members/1', $this->memberForm('Admin', primary: SystemGroup::Registered->value))->assertRedirect('/admin/members/1');
        self::assertSame(SystemGroup::Administrator->value, (int) $this->scalar('SELECT primary_group_id FROM users WHERE id = 1'));
        $admin->get('/admin')->assertOk();
    }

    public function testTheServerCanMakeSomeoneAFullAdministratorAgain(): void
    {
        $this->memberClient('Mira');
        $mira = $this->userId('Mira');
        [$code, $out] = $this->console(['bin/inferno', 'admin:grant', 'Mira', '--yes']);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Mira is a full administrator now.', $out);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$mira, SystemGroup::Administrator->value]));
        $client = $this->newClient();
        $client->login('Mira', 'Member-pass-4-x')->assertRedirect('/');
        $client->get('/admin')->assertOk();

        // What still stands in the way is named, not changed.
        $this->memberClient('Lea');
        static::$db->insert('user_groups', ['title' => 'Blocked', 'display_priority' => 1, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        $blocked = (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Blocked'");
        $container = $this->app()->container;
        $container->get(PermissionService::class)->saveEntries($blocked, 0, ['admin.access' => PermissionValue::Never]);
        $container->get(UserRepository::class)->setGroups($this->userId('Lea'), SystemGroup::Registered->value, [$blocked]);
        [$code, $out] = $this->console(['bin/inferno', 'admin:grant', 'Lea', '--yes']);
        self::assertSame(1, $code);
        self::assertStringContainsString('Blocked', $out);

        [$code, $out] = $this->console(['bin/inferno', 'admin:grant', 'Nobody', '--yes']);
        self::assertSame(1, $code);
        self::assertStringContainsString('No member is called "Nobody".', $out);
    }

    public function testMovingAThreadTakesTheRightToMoveThreadsInTheTargetForum(): void
    {
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($jonas, 'Where does this go');
        $mover = $this->memberClient('Mira');
        $movers = $this->group('Movers', ['forum.view' => PermissionValue::Allow, 'forum.view_threads' => PermissionValue::Allow, 'forum_mod.move' => PermissionValue::Allow], self::GENERAL);
        $this->app()->container->get(UserRepository::class)->setGroups($this->userId('Mira'), SystemGroup::Registered->value, [$movers]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();

        // Seeing the announcements forum is not enough to move threads there.
        $mover->post("/threads/{$thread}/moderate", ['action' => 'move', 'node_id' => (string) self::ANNOUNCEMENTS])->assertStatus(403);
        self::assertSame(self::GENERAL, (int) $this->thread($thread)['node_id']);
        $mover->get("/threads/{$thread}/where-does-this-go")->assertOk()->assertSee('<option value="' . self::ANNOUNCEMENTS . '" disabled');

        // With the right there too, it moves. Jonas may not read threads there, so the alert,
        // which would name the forum, is not sent.
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries($movers, self::ANNOUNCEMENTS, ['forum.view' => PermissionValue::Allow, 'forum.view_threads' => PermissionValue::Allow, 'forum_mod.move' => PermissionValue::Allow]);
        $permissions->saveEntries(SystemGroup::Registered->value, self::ANNOUNCEMENTS, ['forum.view_threads' => PermissionValue::Deny]);
        $mover->post("/threads/{$thread}/moderate", ['action' => 'move', 'node_id' => (string) self::ANNOUNCEMENTS])->assertRedirect();
        self::assertSame(self::ANNOUNCEMENTS, (int) $this->thread($thread)['node_id']);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'thread_moved'", [$this->userId('Jonas')]));

        $mover->post("/threads/{$thread}/moderate", ['action' => 'move', 'node_id' => (string) self::GENERAL])->assertRedirect();
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE user_id = ? AND alert_type = 'thread_moved'", [$this->userId('Jonas')]));

        // Planning a move into a forum without that right is refused as well.
        $permissions->saveEntries($movers, self::ANNOUNCEMENTS, ['forum.view' => PermissionValue::Allow, 'forum.view_threads' => PermissionValue::Allow]);
        $mover->post("/threads/{$thread}/schedule", ['action' => 'move', 'run_at' => date('Y-m-d\TH:i', $this->clock->timestamp() + 86_400), 'node_id' => (string) self::ANNOUNCEMENTS])->assertRedirect();
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_schedules WHERE thread_id = ?', [$thread]));
        $mover->get("/threads/{$thread}/schedule")->assertSee(self::ERROR_FORUM);
    }

    /**
     * A group with the given entries at one level (node 0: board-wide).
     *
     * @param array<string, PermissionValue> $entries
     */
    private function group(string $title, array $entries, int $nodeId = 0): int
    {
        $id = static::$db->insert('user_groups', ['title' => $title, 'display_priority' => 10, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        $this->app()->container->get(PermissionService::class)->saveEntries($id, $nodeId, $entries);
        return $id;
    }

    /**
     * A member who additionally belongs to a group holding only the given board-wide permissions.
     *
     * @param list<string> $permissions
     */
    private function delegate(string $name, array $permissions): TestClient
    {
        $client = $this->memberClient($name);
        $groupId = $this->group("Delegates {$name}", array_fill_keys($permissions, PermissionValue::Allow));
        $this->app()->container->get(UserRepository::class)->setGroups($this->userId($name), SystemGroup::Registered->value, [$groupId]);
        return $client;
    }

    /**
     * @param list<int> $secondary
     * @return array<string, mixed>
     */
    private function memberForm(string $name, int $primary = 2, array $secondary = [], string $title = '', string $password = ''): array
    {
        return [
            'username' => $name,
            'email' => strtolower(preg_replace('/\W/', '', $name) ?? '') . '@example.test',
            'state' => 'valid',
            'primary_group_id' => (string) $primary,
            'secondary_groups' => array_map(strval(...), $secondary),
            'custom_title' => $title,
            'password' => $password,
        ];
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string}
     */
    private function console(array $argv): array
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $code = new ConsoleApplication($this->app())->run($argv, new Output($stream));
        rewind($stream);
        return [$code, (string) stream_get_contents($stream)];
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
