<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;

/**
 * Administration over the REST API: accounts, their groups and forums, with
 * the "admin" scope and an administrator's rights, and never the team's own
 * accounts and groups.
 */
final class ApiAdminTest extends ForumTestCase
{
    public function testAccountsAreCreatedFoundAndChanged(): void
    {
        $key = $this->key('Admin', ApiScope::Admin);
        $supporters = static::$db->insert('user_groups', ['title' => 'Supporters', 'description' => 'They pay the server.', 'created_at' => 1]);

        $made = $this->call('POST', '/admin/members', ['username' => 'Kim', 'email' => 'Kim@example.test', 'email_confirmed' => true, 'group_ids' => [$supporters]], $key)->assertStatus(201)->json()['data'];
        self::assertSame(['Kim', 'kim@example.test', true, 'valid', 2, [$supporters], false], [$made['username'], $made['email'], $made['email_confirmed'], $made['state'], $made['primary_group_id'], $made['group_ids'], $made['is_team']]);
        // Without a password, the member sets one with a link by e-mail.
        self::assertSame('', $this->scalar('SELECT password_hash FROM users WHERE id = ?', [$made['id']]));
        $this->newClient()->post('/password/forgot', ['email' => 'kim@example.test']);
        self::assertStringContainsString('kim@example.test', json_encode($this->mail->messages, JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR));

        $this->call('POST', '/admin/members', ['username' => 'Lou', 'email' => 'lou@example.test', 'password' => 'a-long-enough-pass-9'], $key)->assertStatus(201);
        $this->newClient()->login('Lou', 'a-long-enough-pass-9')->assertRedirect('/');
        self::assertSame(['username', 'email'], array_keys($this->call('POST', '/admin/members', ['username' => 'Kim', 'email' => 'kim@example.test'], $key)->assertStatus(422)->json()['errors']));
        self::assertSame(['group_ids'], array_keys($this->call('POST', '/admin/members', ['username' => 'Max', 'email' => 'max@example.test', 'group_ids' => [999]], $key)->assertStatus(422)->json()['errors']));

        $names = fn (string $query): array => array_column($this->call('GET', "/admin/members{$query}", null, $key)->assertOk()->json()['data'], 'username');
        self::assertSame(['Lou', 'Kim', 'Admin'], $names(''));
        self::assertSame(['Kim'], $names('?email=KIM@example.test'));
        self::assertSame(['Kim'], $names("?group_id={$supporters}"));
        self::assertSame(['Lou'], $names('?q=lo'));
        self::assertSame([], $names('?state=disabled'));
        $page = $this->call('GET', '/admin/members?per_page=1&page=2', null, $key)->json();
        self::assertSame(['Kim', ['page' => 2, 'per_page' => 1, 'total' => 3, 'pages' => 3]], [$page['data'][0]['username'], $page['meta']]);

        $changed = $this->call('PATCH', "/admin/members/{$made['id']}", ['username' => 'Kimberly', 'custom_title' => 'Gardener'], $key)->assertOk()->json()['data'];
        self::assertSame(['Kimberly', 'Gardener', [$supporters]], [$changed['username'], $changed['custom_title'], $changed['group_ids']], 'Groups that are not named stay.');
        self::assertSame('disabled', $this->call('PATCH', "/admin/members/{$made['id']}", ['state' => 'disabled'], $key)->assertOk()->json()['data']['state']);
        foreach (['email' => 'other@example.test', 'password' => 'a-long-enough-pass-9', 'nickname' => 'K'] as $name => $value) {
            self::assertSame([$name === 'nickname' ? 'member' : $name], array_keys($this->call('PATCH', "/admin/members/{$made['id']}", [$name => $value], $key)->assertStatus(422)->json()['errors']));
        }

        $this->call('DELETE', "/admin/members/{$made['id']}", null, $key)->assertStatus(422);
        $this->call('DELETE', "/admin/members/{$made['id']}?confirm_username=Kimberly", null, $key)->assertStatus(204);
        $this->call('GET', "/admin/members/{$made['id']}", null, $key)->assertStatus(404);
        self::assertSame(['member_create', 'member_create', 'member_update', 'member_update', 'member_delete'], static::$db->column('SELECT action FROM admin_log ORDER BY id'));
    }

    public function testGroupsAreGivenAndTakenOneAtATime(): void
    {
        $key = $this->key('Admin', ApiScope::Admin);
        $mira = $this->createMember('Mira')->id;
        [$a, $b] = array_map(static fn (string $title): int => static::$db->insert('user_groups', ['title' => $title, 'created_at' => 1]), ['Supporters', 'Testers']);

        self::assertSame([$a], $this->call('PUT', "/admin/members/{$mira}/groups/{$a}", [], $key)->assertOk()->json()['data']['group_ids']);
        self::assertSame([$a, $b], $this->call('PUT', "/admin/members/{$mira}/groups/{$b}", [], $key)->assertOk()->json()['data']['group_ids']);
        $this->call('PUT', "/admin/members/{$mira}/groups/{$b}", [], $key)->assertOk();
        self::assertSame([$b], $this->call('DELETE', "/admin/members/{$mira}/groups/{$a}", null, $key)->assertOk()->json()['data']['group_ids']);
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM admin_log'), 'What changes nothing is not logged.');
        $this->call('DELETE', "/admin/members/{$mira}/groups/2", null, $key)->assertStatus(422);
        $this->call('PUT', "/admin/members/{$mira}/groups/999", [], $key)->assertStatus(404);

        $groups = array_column($this->call('GET', '/admin/groups', null, $key)->assertOk()->json()['data'], null, 'id');
        self::assertSame([1, true, false], [$groups[$b]['member_count'], $groups[SystemGroup::Moderator->value]['is_team'], $groups[$b]['is_team']]);
        self::assertArrayNotHasKey(SystemGroup::Guest->value, $groups);
    }

    /** Whoever finds a key must not be able to take over the board with it. */
    public function testTheTeamIsOutOfReach(): void
    {
        $key = $this->key('Admin', ApiScope::Admin);
        $mira = $this->createMember('Mira')->id;
        $moni = $this->createMember('Moni', group: SystemGroup::Moderator->value)->id;
        foreach ([
            ['PATCH', '/admin/members/1', ['username' => 'Root']],
            ['PATCH', "/admin/members/{$moni}", ['state' => 'disabled']],
            ['DELETE', "/admin/members/{$moni}?confirm_username=Moni", null],
            ['PATCH', "/admin/members/{$mira}", ['primary_group_id' => SystemGroup::Administrator->value]],
            ['PATCH', "/admin/members/{$mira}", ['group_ids' => [SystemGroup::Moderator->value]]],
            ['PUT', "/admin/members/{$mira}/groups/" . SystemGroup::Administrator->value, []],
            ['POST', '/admin/members', ['username' => 'Eve', 'email' => 'eve@example.test', 'group_ids' => [SystemGroup::Administrator->value]]],
        ] as [$method, $path, $body]) {
            self::assertSame('staff_protected', $this->call($method, $path, $body, $key)->assertStatus(403)->json()['code'], "{$method} {$path}");
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM admin_log'));

        // Neither the scope without the rights nor the rights without the scope.
        foreach (['/admin/members', '/admin/groups', '/admin/status', '/admin/forums/5'] as $path) {
            self::assertSame('forbidden', $this->call('GET', $path, null, $this->key('Mira', ApiScope::Admin))->assertStatus(403)->json()['code']);
            self::assertSame('insufficient_scope', $this->call('GET', $path, null, $this->key('Admin', ApiScope::Read, ApiScope::Write, ApiScope::Moderate))->assertStatus(403)->json()['code']);
            $this->newClient()->get("/api/v1{$path}")->assertStatus(401);
        }
        // Members cannot give a key of their own this scope, not even administrators.
        $admin = $this->adminClient();
        $admin->get('/account/api-keys')->assertOk()->assertDontSee('value="admin"');
        $admin->post('/account/api-keys', ['name' => 'Own', 'scopes' => ['admin'], 'expires_days' => '30'])->assertOk();
        self::assertSame('read', $this->scalar("SELECT scopes FROM api_keys WHERE name = 'Own'"));
        $admin->get('/admin/api-keys')->assertOk()->assertSee('value="admin"');
    }

    public function testForumsAreBuiltOverTheApi(): void
    {
        $key = $this->key('Admin', ApiScope::Admin);
        $category = $this->call('POST', '/admin/forums', ['type' => 'category', 'title' => 'Auf Deutsch', 'language' => 'de'], $key)->assertStatus(201)->json()['data'];
        self::assertSame(['category', 'de', 0], [$category['type'], $category['language'], $category['parent_id']]);
        $forum = $this->call('POST', '/admin/forums', ['title' => 'Werkstatt', 'parent_id' => $category['id'], 'mode' => 'questions', 'rules' => 'Be **kind**.', 'rules_ack' => true], $key)->assertStatus(201)->json()['data'];
        self::assertSame(['forum', true, true, 'questions', 'Be **kind**.', null], [$forum['type'], $forum['allow_posting'], $forum['count_messages'], $forum['mode'], $forum['rules'], $forum['language']]);

        // Only what is named changes.
        $changed = $this->call('PATCH', "/admin/forums/{$forum['id']}", ['title' => 'Holzwerkstatt', 'moderate_threads' => true], $key)->assertOk()->json()['data'];
        self::assertSame(['title' => 'Holzwerkstatt', 'moderate_threads' => true] + $forum, ['title' => $changed['title'], 'moderate_threads' => $changed['moderate_threads']] + $changed);
        self::assertSame('holzwerkstatt', $this->node($forum['id'])['slug']);
        self::assertSame(['title', 'slug', 'moderate_threads'], array_column(json_decode((string) $this->scalar("SELECT changes FROM admin_log WHERE action = 'node_update'"), true), 'field'));

        self::assertSame(['mode'], array_keys($this->call('PATCH', "/admin/forums/{$forum['id']}", ['mode' => 'chaos'], $key)->assertStatus(422)->json()['errors']));
        self::assertSame(['language'], array_keys($this->call('PATCH', "/admin/forums/{$forum['id']}", ['language' => 'en'], $key)->assertStatus(422)->json()['errors']));
        self::assertSame(['forum'], array_keys($this->call('PATCH', "/admin/forums/{$forum['id']}", ['name' => 'x'], $key)->assertStatus(422)->json()['errors']));
        self::assertSame(['title'], array_keys($this->call('POST', '/admin/forums', [], $key)->assertStatus(422)->json()['errors']));

        self::assertSame('conflict', $this->call('DELETE', "/admin/forums/{$category['id']}", null, $key)->assertStatus(409)->json()['code']);
        $this->call('DELETE', "/admin/forums/{$forum['id']}", null, $key)->assertStatus(204);
        $this->call('DELETE', "/admin/forums/{$category['id']}", null, $key)->assertStatus(204);
        $this->call('GET', "/admin/forums/{$forum['id']}", null, $key)->assertStatus(404);
    }

    public function testMonitoringReadsTheSystemStatus(): void
    {
        $status = $this->call('GET', '/admin/status', null, $this->key('Admin', ApiScope::Admin))->assertOk()->json()['data'];
        self::assertContains($status['state'], ['ok', 'warning', 'problem']);
        self::assertGreaterThan(5, count($status['checks']));
        self::assertSame(['group', 'name', 'state', 'detail', 'hint'], array_keys($status['checks'][0]));
    }

    public function testRegistrationsAreDecidedOn(): void
    {
        $key = $this->key('Admin', ApiScope::Moderate);
        [$kim, $eve] = array_map(fn (string $name): int => $this->createMember($name)->id, ['Kim', 'Eve']);
        static::$db->execute('UPDATE users SET state = ? WHERE id IN (?)', ['moderated', [$kim, $eve]]);

        $waiting = $this->call('GET', '/moderation/registrations', null, $key)->assertOk()->json();
        self::assertSame([2, ['Kim', 'Eve'], 'kim@example.test'], [$waiting['meta']['total'], array_column(array_column($waiting['data'], 'member'), 'username'), $waiting['data'][0]['email']]);
        self::assertSame('Kim', $this->call('POST', "/moderation/registrations/{$kim}/approve", [], $key)->assertOk()->json()['data']['username']);
        self::assertSame('valid', $this->scalar('SELECT state FROM users WHERE id = ?', [$kim]));
        $this->call('POST', "/moderation/registrations/{$kim}/approve", [], $key)->assertStatus(409);
        $this->call('POST', "/moderation/registrations/{$eve}/reject", ['reason' => 'Spam'], $key)->assertStatus(204);
        self::assertNull($this->scalar('SELECT id FROM users WHERE id = ?', [$eve]));
        $this->call('GET', '/moderation/registrations', null, $this->key('Kim', ApiScope::Moderate))->assertStatus(403);
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function call(string $method, string $path, ?array $body, string $key): TestResponse
    {
        return $this->newClient()->json($method, '/api/v1' . $path, $body, ['Authorization' => 'Bearer ' . $key]);
    }

    private function key(string $username, ApiScope ...$scopes): string
    {
        $user = (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
        return $this->app()->container->get(ApiKeys::class)->create('Test key', $user, array_values($scopes), 0, 1)[0];
    }
}
