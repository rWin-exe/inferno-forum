<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;

/**
 * The team page, and searching within one thread.
 */
final class StaffAndThreadSearchTest extends ForumTestCase
{
    private const int INTRODUCTIONS = 3;

    public function testTheTeamPageListsEachStaffMemberOnceUnderTheirHighestGroup(): void
    {
        $jonas = $this->createMember('Jonas Mod', group: SystemGroup::Moderator->value);
        $both = $this->createMember('Rhea', group: SystemGroup::Administrator->value);
        static::$db->insert('user_group_members', ['user_id' => $both->id, 'group_id' => SystemGroup::Moderator->value], idColumn: null);
        $banned = $this->createMember('Former Mod', group: SystemGroup::Moderator->value);
        static::$db->execute('UPDATE users SET is_banned = 1 WHERE id = ?', [$banned->id]);
        static::$db->execute("UPDATE users SET custom_title = 'Keeper of the keys' WHERE id = ?", [$both->id]);
        static::$db->execute('UPDATE users SET is_staff = 1 WHERE id IN (?)', [[$jonas->id, $both->id, $banned->id]]);
        $this->createMember('Mira');

        $guest = $this->newClient();
        $page = $guest->get('/staff')->assertOk()->assertSee('The team');
        $admins = self::group($page, SystemGroup::Administrator->value);
        $mods = self::group($page, SystemGroup::Moderator->value);
        self::assertStringContainsString('>Admin<', $admins);
        self::assertStringContainsString('>Rhea<', $admins);
        self::assertStringContainsString('Keeper of the keys', $admins);
        self::assertStringContainsString('>Jonas Mod<', $mods);
        self::assertStringNotContainsString('Rhea', $mods, 'listed once, under the highest group');
        self::assertStringNotContainsString('Former Mod', $page->body());
        self::assertStringNotContainsString('>Mira<', $page->body());
        self::assertStringNotContainsString('conversations/add', $page->body(), 'guests cannot start conversations');
        $guest->get('/')->assertSee('href="/staff"');

        // Members can write to them, but not to themselves.
        $mira = $this->newClient();
        $mira->login('Mira', 'Member-password-1')->assertRedirect('/');
        $page = $mira->get('/staff')->assertOk();
        self::assertMatchesRegularExpression('~conversations/add\?to=Jonas(%20|\+)Mod~', $page->body());
        $jonasClient = $this->newClient();
        $jonasClient->login('Jonas Mod', 'Member-password-1')->assertRedirect('/');
        self::assertDoesNotMatchRegularExpression('~to=Jonas(%20|\+)Mod~', $jonasClient->get('/staff')->assertOk()->body());

        // Online, unless they hide it.
        self::assertStringContainsString('online now', self::group($mira->get('/staff'), SystemGroup::Moderator->value));
        static::$db->execute('UPDATE users SET show_online = 0 WHERE id = ?', [$jonas->id]);
        self::assertStringNotContainsString('online now', self::group($mira->get('/staff'), SystemGroup::Moderator->value));

        // Without permission to view profiles, there is no team page.
        $entries = [];
        foreach (static::$db->select('SELECT permission, value FROM permission_entries WHERE group_id = ? AND node_id = 0', [SystemGroup::Guest->value]) as $row) {
            $entries[(string) $row['permission']] = PermissionValue::from((int) $row['value']);
        }
        unset($entries['general.view_profiles']);
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Guest->value, 0, $entries);
        $guest = $this->newClient();
        $guest->get('/staff')->assertRedirect('/login');
        $guest->get('/')->assertDontSee('href="/staff"');
    }

    public function testThreadsWithSeveralPagesOfferTheSearch(): void
    {
        $this->app()->container->get(Settings::class)->save([Setting::PostsPerPage->value => 5]);
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira);
        $this->newClient()->follow($this->newClient()->get("/threads/{$thread}"))->assertOk()->assertDontSee('id="thread-search"');
        for ($i = 1; $i <= 5; $i++) {
            $this->reply($mira, $thread, "Reply {$i}");
        }
        $guest = $this->newClient();
        $page = $guest->follow($guest->get("/threads/{$thread}"))->assertOk();
        $page->assertSee('id="thread-search"');
        $page->assertSee('name="thread" value="' . $thread . '"');
    }

    private static function group(TestResponse $response, int $groupId): string
    {
        return (string) self::between($response->body(), 'data-staff-group="' . $groupId . '"', '</section>');
    }

    private static function between(string $html, string $start, string $end): ?string
    {
        $from = strpos($html, $start);
        if ($from === false) {
            return null;
        }
        $to = strpos($html, $end, $from);
        return substr($html, $from, $to === false ? null : $to - $from);
    }
}
