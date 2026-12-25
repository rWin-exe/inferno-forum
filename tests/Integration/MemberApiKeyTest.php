<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Privacy\AccountEraser;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;

/**
 * API keys members make for themselves: only where their group may, with
 * the password, an e-mail about it, a limit, revoking, and keys that stop
 * working when the group loses the permission.
 */
final class MemberApiKeyTest extends ForumTestCase
{
    private const string PASSWORD = 'Member-pass-4-x';

    public function testOnlyGroupsWithThePermissionSeeKeys(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->get('/account')->assertOk()->assertDontSee('/account/api-keys');
        $mira->get('/account/security')->assertOk()->assertDontSee('Manage API keys');
        $mira->get('/account/api-keys')->assertStatus(403);
        $mira->post('/account/api-keys', $this->fields('Notifier'))->assertStatus(403);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM api_keys'));

        // Moderators may, as on a new board.
        $this->createMember('Moder', 'Member-pass-5-x', SystemGroup::Moderator->value);
        $moder = $this->newClient();
        $moder->login('Moder', 'Member-pass-5-x')->assertRedirect('/');
        $moder->get('/account')->assertOk()->assertSee('href="/account/api-keys"');
        $moder->get('/account/security')->assertOk()->assertSee('No API key acts as your account yet.');
    }

    public function testMakingAKeyNeedsARecentConfirmationAndTellsTheMember(): void
    {
        $mira = $this->memberClient('Mira');
        $this->allowKeys(true);
        $mira->get('/account/api-keys')->assertOk()->assertSee('Valid for')->assertSee('Until I revoke it');

        // Signed in a while ago: the page asks to confirm it is Mira first.
        $this->clock->advance(\Time\Duration::fromMinutes(16));
        $mira->get('/account/api-keys')->assertRedirect('/confirm?return=%2Faccount%2Fapi-keys');
        $mira->post('/account/api-keys', $this->fields('Notifier'), ['Referer' => 'http://localhost/account/api-keys'])->assertRedirect('/confirm?return=%2Faccount%2Fapi-keys&resend=1');
        $this->confirmAgain($mira, self::PASSWORD);
        $mira->follow($mira->post('/account/api-keys', [...$this->fields('Notifier'), 'scopes' => []], ['Referer' => 'http://localhost/account/api-keys']))
            ->assertSee('Choose at least one scope.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM api_keys'));

        // Writing brings reading along; the key is shown once.
        $page = $mira->post('/account/api-keys', [...$this->fields('Notifier'), 'scopes' => ['write']])->assertOk();
        self::assertSame(1, preg_match('~<code class="api-key-value" id="new-api-key">(ifb_[A-Za-z0-9_-]{43})</code>~', $page->body(), $m));
        $key = $m[1];
        $row = $this->row('SELECT user_id, scopes, self_service, created_by, expires_at FROM api_keys');
        self::assertSame(
            ['user_id' => $this->userId('Mira'), 'scopes' => 'read,write', 'self_service' => true, 'created_by' => $this->userId('Mira'), 'expires_at' => $this->clock->timestamp() + 90 * 86_400],
            [...$row ?? [], 'user_id' => (int) ($row['user_id'] ?? 0), 'self_service' => (bool) ($row['self_service'] ?? false), 'created_by' => (int) ($row['created_by'] ?? 0), 'expires_at' => (int) ($row['expires_at'] ?? 0)],
        );
        $listed = $mira->get('/account/api-keys')->assertOk()->assertSee('Notifier')->assertSee(substr($key, 0, 12) . '…')->assertSee('Read, Write');
        $listed->assertDontSee($key);

        $api = $this->newClient();
        self::assertSame(['Mira', ['read', 'write']], [
            $api->get('/api/v1/me', $this->auth($key))->assertOk()->json()['data']['username'],
            $api->get('/api/v1/me', $this->auth($key))->json()['data']['scopes'],
        ]);

        $mails = array_values(array_filter($this->mail->messages, static fn (\Inferno\Mail\Message $m): bool => $m->to === 'mira@example.test'));
        self::assertCount(1, $mails);
        self::assertSame('New API key for your account at Test Board', $mails[0]->subject);
        self::assertStringContainsString('Notifier', $mails[0]->html);
        self::assertStringContainsString('Read, Write', $mails[0]->html);
        self::assertStringContainsString('http://localhost/account/api-keys', $mails[0]->html);
        self::assertStringNotContainsString($key, $mails[0]->html, 'The key itself is never e-mailed.');
        $mira->get('/account/security')->assertOk()->assertSee('1 API key acts as your account.');
    }

    public function testKeysStopWhenTheGroupLosesThePermission(): void
    {
        $this->memberClient('Mira');
        $this->allowKeys(true);
        $keys = $this->app()->container->get(ApiKeys::class);
        $own = $keys->create('Own', $this->userId('Mira'), [ApiScope::Read], 0, $this->userId('Mira'), selfService: true)[0];
        $team = $keys->create('Team', $this->userId('Mira'), [ApiScope::Read], 0, 1)[0];
        $api = $this->newClient();
        $api->get('/api/v1/me', $this->auth($own))->assertOk();

        $this->allowKeys(false);
        $refused = $api->get('/api/v1/me', $this->auth($own))->assertStatus(403);
        self::assertStringContainsString('may no longer create API keys', $refused->json()['error']);
        self::assertSame('keys_not_allowed', $refused->json()['code']);
        // Keys administrators made for the account do not depend on the permission.
        $api->get('/api/v1/me', $this->auth($team))->assertOk();

        // The member can still see and revoke what acts as them, but not make more.
        $mira = $this->newClient();
        $mira->login('Mira', self::PASSWORD);
        $page = $mira->get('/account/api-keys')->assertOk()->assertSee('Own')->assertSee('Team')->assertSee('Made by the team');
        $page->assertDontSee('name="current_password"');
        $mira->post('/account/api-keys', $this->fields('Another'))->assertStatus(403);

        $this->allowKeys(true);
        $api->get('/api/v1/me', $this->auth($own))->assertOk();
    }

    public function testMembersRevokeOnlyKeysThatActAsThem(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        $this->allowKeys(true);
        $keys = $this->app()->container->get(ApiKeys::class);
        [$miraKey, $miraId] = $keys->create('Mira’s', $this->userId('Mira'), [ApiScope::Read], 0, $this->userId('Mira'), selfService: true);
        [$jonasKey, $jonasId] = $keys->create('Jonas’s', $this->userId('Jonas'), [ApiScope::Read], 0, $this->userId('Jonas'), selfService: true);

        $mira->post("/account/api-keys/{$jonasId}/revoke")->assertStatus(404);
        $this->newClient()->get('/api/v1/me', $this->auth($jonasKey))->assertOk();

        $mira->follow($mira->post("/account/api-keys/{$miraId}/revoke")->assertRedirect('/account/api-keys'))->assertSee('The key has been revoked.')->assertDontSee('Mira’s');
        $this->newClient()->get('/api/v1/me', $this->auth($miraKey))->assertStatus(401);
        $mira->post("/account/api-keys/{$miraId}/revoke")->assertStatus(404);
    }

    public function testAMemberHasAtMostTenWorkingKeys(): void
    {
        $mira = $this->memberClient('Mira');
        $this->allowKeys(true);
        $keys = $this->app()->container->get(ApiKeys::class);
        for ($i = 1; $i <= 10; $i++) {
            $keys->create("Key {$i}", $this->userId('Mira'), [ApiScope::Read], 0, $this->userId('Mira'), selfService: true);
        }
        $mira->get('/account/api-keys')->assertOk()->assertSee('You can have up to 10 working keys.')->assertDontSee('name="current_password"');
        $mira->follow($mira->post('/account/api-keys', $this->fields('Eleventh'), ['Referer' => 'http://localhost/account/api-keys']))
            ->assertSee('You can have up to 10 working keys.');
        self::assertSame(10, (int) $this->scalar('SELECT COUNT(*) FROM api_keys'));

        // Keys the team made, and revoked ones, do not count.
        $keys->create('Team', $this->userId('Mira'), [ApiScope::Read], 0, 1);
        $keys->revoke((int) $this->scalar('SELECT MIN(id) FROM api_keys'));
        $mira->post('/account/api-keys', $this->fields('Eleventh'))->assertOk()->assertSee('data-copy="#new-api-key"');
    }

    public function testKeysAreExportedWithoutThemselvesAndDeletedWithTheAccount(): void
    {
        $this->memberClient('Mira');
        $this->allowKeys(true);
        $keys = $this->app()->container->get(ApiKeys::class);
        $key = $keys->create('Notifier', $this->userId('Mira'), [ApiScope::Read, ApiScope::Write], 0, $this->userId('Mira'), selfService: true)[0];
        $keys->create('Team', $this->userId('Mira'), [ApiScope::Read], 0, 1);

        $user = $this->app()->container->get(UserRepository::class)->find($this->userId('Mira'));
        self::assertNotNull($user);
        $archive = $this->app()->container->get(\Inferno\Privacy\DataExporter::class)->export($user);
        try {
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($archive) === true);
            $exported = json_decode((string) $zip->getFromName('api_keys.json'), true, flags: JSON_THROW_ON_ERROR);
            $zip->close();
        } finally {
            @unlink($archive);
        }
        self::assertIsArray($exported);
        self::assertSame([['Notifier', ['read', 'write'], 'member'], ['Team', ['read'], 'team']], array_map(
            static fn (array $k): array => [$k['name'], $k['scopes'], $k['made_by']],
            $exported,
        ));
        self::assertStringNotContainsString($key, json_encode($exported, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(hash('sha256', $key), json_encode($exported, JSON_THROW_ON_ERROR));

        $this->app()->container->get(AccountEraser::class)->erase($user);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM api_keys'));
    }

    /**
     * @return array<string, mixed>
     */
    private function fields(string $name): array
    {
        return ['name' => $name, 'scopes' => ['read'], 'expires_days' => '90', 'current_password' => self::PASSWORD];
    }

    /** Gives registered members the permission, or takes it away, leaving their other permissions as they are. */
    private function allowKeys(bool $allow): void
    {
        $group = SystemGroup::Registered->value;
        static::$db->execute('DELETE FROM permission_entries WHERE group_id = ? AND node_id = 0 AND permission = ?', [$group, 'general.api_keys']);
        if ($allow) {
            static::$db->insert('permission_entries', ['group_id' => $group, 'node_id' => 0, 'permission' => 'general.api_keys', 'value' => PermissionValue::Allow->value], idColumn: null);
        }
        $this->app()->container->get(PermissionService::class)->rebuildAll();
    }

    /**
     * @return array<string, string>
     */
    private function auth(string $key): array
    {
        return ['Authorization' => 'Bearer ' . $key];
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
