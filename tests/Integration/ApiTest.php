<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Time\Duration;

/**
 * The REST API: key authentication, scopes, the member's permissions,
 * statelessness, JSON errors, rate limits and key management.
 */
final class ApiTest extends ForumTestCase
{
    public function testKeysAuthenticateStatelesslyAsTheirMember(): void
    {
        $this->memberClient('Mira');
        $key = $this->key('Mira', [ApiScope::Read]);
        $api = $this->newClient();

        $missing = $api->get('/api/v1/me')->assertStatus(401);
        self::assertSame('Bearer realm="api"', $missing->header('www-authenticate'));
        self::assertStringContainsString('valid API key', $missing->json()['error']);
        self::assertSame('unauthenticated', $missing->json()['code']);
        $api->get('/api/v1/me', ['Authorization' => 'Bearer ifb_not-a-key'])->assertStatus(401);

        $me = $api->get('/api/v1/me', $this->auth($key))->assertOk();
        self::assertSame(['Mira', ['read']], [$me->json()['data']['username'], $me->json()['data']['scopes']]);
        self::assertSame([], $api->cookies, 'No session, no cookies.');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM sessions WHERE user_id = ?", [$this->userId('Mira')]) - 1, 'Only the browser session from signing in exists.');

        // Revoked and expired keys stop working.
        $expiring = $this->key('Mira', [ApiScope::Read], expiresAt: $this->clock->timestamp() + 60);
        $api->get('/api/v1/me', $this->auth($expiring))->assertOk();
        $this->clock->advance(Duration::fromSeconds(61));
        $api->get('/api/v1/me', $this->auth($expiring))->assertStatus(401);
        $this->app()->container->get(ApiKeys::class)->revoke((int) $this->scalar('SELECT MIN(id) FROM api_keys'));
        $api->get('/api/v1/me', $this->auth($key))->assertStatus(401);

        // Cookies of a signed-in browser do not authenticate API calls.
        $this->memberClient('Jonas')->get('/api/v1/me')->assertStatus(401);
    }

    public function testReadingShowsWhatTheMemberCouldSee(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $open = $this->startThread($mira, 'Open thread', 'First words');
        $this->reply($jonas, $open, 'A reply');
        $hidden = $this->startThread($this->adminClient(), 'Staff thread', 'Secret', node: 3);
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Registered->value, 3, ['forum.view' => PermissionValue::Never]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $key = $this->auth($this->key('Jonas', [ApiScope::Read]));
        $api = $this->newClient();

        $forums = array_column($api->get('/api/v1/forums', $key)->assertOk()->json()['data'], 'title', 'id');
        self::assertArrayHasKey(self::GENERAL, $forums);
        self::assertArrayNotHasKey(3, $forums);
        $api->get('/api/v1/forums/3/threads', $key)->assertStatus(404);
        $api->get("/api/v1/threads/{$hidden}", $key)->assertStatus(404);

        $threads = $api->get('/api/v1/forums/' . self::GENERAL . '/threads?per_page=10', $key)->assertOk()->json();
        self::assertSame('Open thread', $threads['data'][0]['title']);
        self::assertSame(['page' => 1, 'per_page' => 10, 'total' => 1, 'pages' => 1, 'sort' => 'last_post', 'dir' => 'desc'], $threads['meta']);

        $thread = $api->get("/api/v1/threads/{$open}", $key)->assertOk()->json()['data'];
        self::assertSame(['Open thread', 1, 'Mira'], [$thread['title'], $thread['reply_count'], $thread['author']['username']]);
        self::assertSame("http://localhost/threads/{$open}/open-thread", $thread['url']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $thread['created_at']);

        $posts = $api->get("/api/v1/threads/{$open}/posts", $key)->assertOk()->json();
        self::assertSame(['First words', 'A reply'], array_column($posts['data'], 'message'));
        self::assertSame('<p>First words</p>', trim($posts['data'][0]['html']));
        $api->get('/api/v1/posts/' . $posts['data'][1]['id'], $key)->assertOk();
        self::assertSame('Mira', $api->get('/api/v1/members/' . $this->userId('Mira'), $key)->assertOk()->json()['data']['username']);

        // Unknown addresses answer in JSON too.
        self::assertSame(404, $api->get('/api/v1/nothing-here', $key)->assertStatus(404)->status());
        self::assertIsString($api->get('/api/v1/nothing-here', $key)->json()['error']);
        self::assertSame('not_found', $api->get('/api/v1/nothing-here', $key)->json()['code']);
        // The code stays the same in every language; the message does not.
        self::assertSame('not_found', $api->get('/api/v1/nothing-here', [...$key, 'Accept-Language' => 'de'])->json()['code']);
    }

    public function testWritingNeedsTheWriteScopeAndTheMembersRights(): void
    {
        $this->memberClient('Mira');
        $readOnly = $this->auth($this->key('Mira', [ApiScope::Read]));
        $writer = $this->auth($this->key('Mira', [ApiScope::Read, ApiScope::Write]));
        $api = $this->newClient();
        $forum = '/api/v1/forums/' . self::GENERAL . '/threads';

        $refused = $api->post($forum, ['title' => 'From a bot', 'message' => 'Hello'], $readOnly, [], false)->assertStatus(403);
        self::assertStringContainsString('"write"', $refused->json()['error']);
        self::assertSame('insufficient_scope', $refused->json()['code']);
        $invalid = $api->post($forum, ['title' => '', 'message' => 'Hello'], $writer, [], false)->assertStatus(422)->json();
        self::assertSame(['invalid_input', ['title']], [$invalid['code'], array_keys($invalid['errors'])]);

        $created = $api->post($forum, ['title' => 'From a bot', 'message' => 'Hello **world**', 'tags' => 'bots, api'], $writer, [], false)->assertStatus(201)->json()['data'];
        self::assertSame(['From a bot', ['api', 'bots']], [$created['title'], $created['tags']]);
        self::assertSame('Hello **world**', $this->scalar('SELECT message FROM posts WHERE id = ?', [$created['first_post_id']]));
        $this->pass();

        $reply = $api->post("/api/v1/threads/{$created['id']}/posts", ['message' => 'Following up'], $writer, [], false)->assertStatus(201)->json()['data'];
        self::assertSame(['Following up', 1], [$reply['message'], $reply['position']]);

        $invalid = $api->post($forum, ['title' => 'x', 'message' => ''], $writer, [], false)->assertStatus(422)->json();
        self::assertArrayHasKey('title', $invalid['errors']);
        self::assertArrayHasKey('message', $invalid['errors']);

        // The member's own limits apply: here, the flood interval.
        $api->post("/api/v1/threads/{$created['id']}/posts", ['message' => 'Too fast'], $writer, [], false)->assertStatus(429);

        $this->adminClient()->post("/threads/{$created['id']}/moderate", ['action' => 'lock'])->assertRedirect();
        $this->pass();
        $api->post("/api/v1/threads/{$created['id']}/posts", ['message' => 'Locked out'], $writer, [], false)->assertStatus(403);
    }

    public function testKeysOfBannedMembersAndBusyKeysAreRefused(): void
    {
        $this->memberClient('Mira');
        $key = $this->key('Mira', [ApiScope::Read]);
        $api = $this->newClient();

        $keyId = (int) $this->scalar('SELECT id FROM api_keys');
        static::$db->insertMany('rate_limits', [['bucket' => "api:{$keyId}", 'hits' => 300, 'window_started_at' => $this->clock->timestamp(), 'expires_at' => $this->clock->timestamp() + 300]]);
        $busy = $api->get('/api/v1/me', $this->auth($key))->assertStatus(429);
        self::assertSame('300', $busy->header('retry-after'));

        static::$db->update('users', ['is_banned' => true], ['username' => 'Mira']);
        $this->clock->advance(Duration::fromSeconds(301));
        self::assertSame('account_unusable', $api->get('/api/v1/me', $this->auth($key))->assertStatus(403)->json()['code']);
    }

    public function testTermsAndAClosedBoardAreHandledLikeOnTheWebsite(): void
    {
        $mira = $this->memberClient('Mira');
        $key = $this->auth($this->key('Mira', [ApiScope::Read]));
        $this->adminClient()->post('/admin/legal/terms', ['terms_body' => 'New terms.', 'require_acceptance' => '1'])->assertRedirect('/admin/legal');
        $mira->get('/members')->assertRedirect('/legal/accept?return=%2Fmembers');
        // The member behind the key accepts in the browser first.
        $refused = $this->newClient()->get('/api/v1/me', $key)->assertStatus(403)->assertSee('Please accept the current terms first.');
        self::assertSame('terms_not_accepted', $refused->json()['code']);
        preg_match('/name="legal_version\[terms\]" value="(\d+)"/', $mira->get('/legal/accept')->body(), $shown);
        $mira->post('/legal/accept', ['accept' => '1', 'legal_version' => ['terms' => $shown[1] ?? '']])->assertRedirect('/');
        $this->newClient()->get('/api/v1/me', $key)->assertOk();

        $this->app()->container->get(Settings::class)->save(['board_closed' => true]);
        self::assertSame('board_closed', $this->newClient()->get('/api/v1/me', $key)->assertStatus(503)->json()['code']);
    }

    public function testOnlyFullAdministratorsManageKeys(): void
    {
        $this->memberClient('Mira');
        $admin = $this->adminClient();
        $page = $admin->post('/admin/api-keys', ['name' => 'Discord bot', 'username' => 'Mira', 'scopes' => ['read', 'write'], 'expires_days' => '30'])->assertOk();
        self::assertSame(1, preg_match('/<code class="api-key-value" id="new-api-key">(ifb_[A-Za-z0-9_-]{43})<\/code>/', $page->body(), $m));
        $row = $this->row('SELECT * FROM api_keys') ?? [];
        self::assertSame(hash('sha256', $m[1]), $row['key_hash'], 'Only a hash is stored.');
        self::assertSame(['read,write', $this->clock->timestamp() + 30 * 86_400], [$row['scopes'], (int) $row['expires_at']]);
        $this->newClient()->get('/api/v1/me', $this->auth($m[1]))->assertOk();
        $admin->get('/admin/api-keys')->assertOk()->assertDontSee($m[1])->assertSee(substr($m[1], 0, 12));

        $admin->post('/admin/api-keys', ['name' => 'No scopes', 'username' => 'Mira'], ['Referer' => 'http://localhost/admin/api-keys'])->assertRedirect('/admin/api-keys');
        $admin->post('/admin/api-keys', ['name' => 'Nobody', 'username' => 'Nobody', 'scopes' => ['read']], ['Referer' => 'http://localhost/admin/api-keys'])->assertRedirect('/admin/api-keys');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM api_keys'));

        $admin->post('/admin/api-keys/' . (int) $row['id'] . '/revoke')->assertRedirect('/admin/api-keys');
        $this->newClient()->get('/api/v1/me', $this->auth($m[1]))->assertStatus(401);
        self::assertSame(['api_key_create', 'api_key_revoke'], static::$db->column("SELECT action FROM admin_log WHERE action LIKE 'api!_key%' ESCAPE '!' ORDER BY id"));
        $this->memberClient('Jonas')->get('/admin/api-keys')->assertStatus(403);
    }

    /**
     * @param list<ApiScope> $scopes
     */
    private function key(string $username, array $scopes, int $expiresAt = 0): string
    {
        return $this->app()->container->get(ApiKeys::class)->create('Test key', $this->userId($username), $scopes, $expiresAt, 1)[0];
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
