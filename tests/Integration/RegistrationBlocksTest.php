<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Moderation\RegistrationBlocks;
use Inferno\Permission\PermissionService;
use Inferno\Settings\Settings;
use Inferno\System\BackgroundTasks;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Time\Duration;

final class RegistrationBlocksTest extends ForumTestCase
{
    /** Requests from the test client come from 127.0.0.1, which may say where they come from. */
    protected static function config(): array
    {
        return ['app' => ['trusted_proxies' => ['127.0.0.1']]];
    }

    public function testTheSpamCleanerAlsoRemovesProfilePostsAndConversationsNobodyAnswered(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $spammer = $this->memberClient('Spammy');
        $miraId = $this->userId('Mira');
        $spammer->post("/members/{$miraId}/profile-posts", ['message' => 'Cheap watches on my site'], ['Referer' => "http://localhost/members/{$miraId}/mira?tab=profile-posts"])->assertRedirect();
        $unanswered = $this->startConversation($spammer, 'Mira', 'Cheap watches');
        $this->clock->advance(Duration::fromMinutes(2));
        $answered = $this->startConversation($spammer, 'Jonas', 'Cheap bags');
        $jonas->postJson("/conversations/{$answered}/reply", ['message' => 'Please stop.'])->assertOk();
        $mira->get('/conversations')->assertSee('Cheap watches');

        $admin = $this->adminClient();
        $spamId = $this->userId('Spammy');
        $admin->get("/mod/spam/{$spamId}")->assertOk()
            ->assertSee('Delete their 0 threads, 0 replies and 1 profile post')
            ->assertSee('Delete the private conversation they started that nobody answered');
        $admin->post("/mod/spam/{$spamId}", ['ban' => '1', 'remove_content' => '1', 'remove_conversations' => '1'])->assertRedirect();
        $admin->get('/')->assertSee('1 profile post deleted, 1 conversation removed');

        self::assertSame('deleted', $this->scalar('SELECT state FROM profile_posts WHERE user_id = ?', [$spamId]));
        self::assertNull($this->row('SELECT id FROM conversations WHERE id = ?', [$unanswered]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ?', [$unanswered]));
        // Where someone answered, the conversation is theirs too, and stays.
        self::assertNotNull($this->row('SELECT id FROM conversations WHERE id = ?', [$answered]));
        $mira->get('/conversations')->assertOk()->assertDontSee('Cheap watches');
        $entry = $this->row("SELECT details FROM moderation_log WHERE action = 'member_spam_clean'");
        self::assertNotNull($entry);
        self::assertStringContainsString('"profile_posts":1', (string) $entry['details']);
        self::assertStringContainsString('"conversations":1', (string) $entry['details']);
    }

    public function testTheSpamCleanerBlocksTheAddressesOnlyTheSpammerUsed(): void
    {
        $this->memberClient('Mira');
        $this->memberClient('Spammy');
        $spamId = $this->userId('Spammy');
        $miraId = $this->userId('Mira');
        static::$db->execute('DELETE FROM login_log');
        $this->signInRecord($spamId, '203.0.113.5');
        $this->signInRecord($spamId, '2001:db8:5:6::99');
        // A café both use: blocking it would keep others out.
        $this->signInRecord($spamId, '192.0.2.44');
        $this->signInRecord($miraId, '192.0.2.44');
        static::$db->update('users', ['created_at' => $this->clock->timestamp() - 90 * 86_400], ['id' => $miraId]);

        $admin = $this->adminClient();
        $form = $admin->get("/mod/spam/{$spamId}")->assertOk();
        $form->assertSee('Keep new accounts from the 2 IP addresses they used in the last 30 days');
        $form->assertSee('One address they used is left out, because established members use them too.');
        $form->assertSee('203.0.113.5')->assertSee('2001:db8:5:6::99')->assertSee('192.0.2.44');

        $admin->post("/mod/spam/{$spamId}", ['ban' => '1', 'block_addresses' => '1', 'block_days' => '10'])->assertRedirect();
        $admin->get('/')->assertSee('2 addresses blocked from registering');
        $blocks = static::$db->select('SELECT ip, user_id, expires_at FROM registration_blocks ORDER BY ip');
        self::assertSame(['2001:db8:5:6::/64', '203.0.113.5'], array_column($blocks, 'ip'));
        self::assertSame($this->clock->timestamp() + 10 * 86_400, (int) $blocks[0]['expires_at']);
        self::assertSame($spamId, (int) $blocks[0]['user_id']);

        // Nobody registers from there, also from elsewhere in the IPv6 network; others still can.
        $this->newClient()->get('/register', $this->from('203.0.113.5'))->assertOk()->assertSee('New accounts cannot be registered from your network')->assertDontSee('name="password"');
        $this->register('Spammy2', '2001:db8:5:6:aaaa::1')->assertRedirect('/register');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Spammy2'"));
        $this->register('Visitor', '192.0.2.44')->assertRedirect('/');
        self::assertNotNull($this->row("SELECT id FROM users WHERE username = 'Visitor'"));

        // A block ends by itself.
        $this->clock->advance(Duration::fromHours(11 * 24));
        $this->app()->container->get(BackgroundTasks::class)->run('registration_blocks');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM registration_blocks'));
        $this->register('Returner', '203.0.113.5')->assertRedirect('/');
    }

    public function testAnotherNewAccountDoesNotProtectAnAddress(): void
    {
        $spamId = $this->createMember('Spammy')->id;
        $secondId = $this->createMember('Spammy2')->id;
        $regularId = $this->createMember('Regular')->id;
        static::$db->execute('DELETE FROM login_log');
        foreach ([$spamId, $secondId] as $id) {
            $this->signInRecord($id, '203.0.113.5');
        }
        $this->signInRecord($spamId, '192.0.2.44');
        $this->signInRecord($regularId, '192.0.2.44');
        $regular = $this->newClient();
        $regular->login('Regular', 'Member-password-1')->assertRedirect('/');
        for ($i = 1; $i <= 5; $i++) {
            $this->startThread($regular, "Recipe {$i}");
            $this->clock->advance(Duration::fromSeconds(60));
        }

        $admin = $this->adminClient();
        $form = $admin->get("/mod/spam/{$spamId}")->assertOk()->assertSee('Keep new accounts from the IP address they used in the last 30 days');
        // The other new account is pointed out, to look at next; the regular is not.
        self::assertSame(1, preg_match('~data-newcomers>(.*?)</div></div></div>~s', $form->body(), $newcomers));
        self::assertStringContainsString("/mod/members/{$secondId}\"", $newcomers[1] ?? '');
        self::assertStringNotContainsString("/mod/members/{$regularId}\"", $newcomers[1] ?? '');

        $admin->post("/mod/spam/{$spamId}", ['ban' => '1', 'block_addresses' => '1', 'block_days' => '10'])->assertRedirect();
        self::assertSame(['203.0.113.5'], static::$db->column('SELECT ip FROM registration_blocks'));
        $admin->get('/mod/log')->assertOk()->assertSee('Addresses blocked from registering: 1')->assertSee('Banned: Yes');
        // Once banned, the first account no longer shows up on the page of the second.
        $admin->get("/mod/spam/{$secondId}")->assertOk()->assertDontSee('data-newcomers');
    }

    public function testModeratorsSeeAndLiftBlocks(): void
    {
        $this->memberClient('Spammy');
        $spamId = $this->userId('Spammy');
        $admin = $this->adminClient();
        $blocks = $this->app()->container->get(RegistrationBlocks::class);
        self::assertTrue($blocks->add($this->visitor(1), '198.51.100.20', 7, 'Bot wave'));
        self::assertFalse($blocks->add($this->visitor(1), '127.0.0.1', 7, ''), 'never the server itself');
        static::$db->update('registration_blocks', ['user_id' => $spamId], ['ip' => '198.51.100.20']);

        $moder = $this->moderator('Moder');
        $moder->get('/mod')->assertOk()->assertSee('href="/mod/registration-blocks"');
        $page = $moder->get('/mod/registration-blocks')->assertOk()->assertSee('Bot wave')->assertSee('Spammy')->assertSee('198.51.100.20')->assertSee('Block an address');

        // Who may not see addresses everywhere still lifts blocks, but sees no address and adds none.
        static::$db->insert('permission_entries', ['group_id' => SystemGroup::Moderator->value, 'node_id' => self::GENERAL, 'permission' => 'forum_mod.view_ips', 'value' => 3], idColumn: null);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $moder->get('/mod/registration-blocks')->assertOk()->assertSee('Bot wave')->assertDontSee('198.51.100.20')->assertDontSee('Block an address');
        $moder->post('/mod/registration-blocks', ['ip' => '198.51.100.21', 'days' => '3'])->assertStatus(403);
        $this->memberClient('Mira')->get('/mod/registration-blocks')->assertStatus(403);

        $id = (int) $this->scalar('SELECT id FROM registration_blocks');
        $moder->post("/mod/registration-blocks/{$id}/lift")->assertRedirect('/mod/registration-blocks');
        $moder->get('/mod/registration-blocks')->assertSee('The block is lifted.')->assertSee('No address is blocked.');
        self::assertSame(['registration_block', 'registration_unblock'], static::$db->column("SELECT action FROM moderation_log WHERE action LIKE 'registration_%' ORDER BY id"));
        // The log shows no address to those who may read it.
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE details LIKE '%198.51.100%' OR content_title LIKE '%198.51.100%'"));

        // Administrators add blocks by hand, an IPv6 address for its network.
        $admin->post('/mod/registration-blocks', ['ip' => '2001:db8:7:8::1', 'days' => '400', 'reason' => 'Proxy'])->assertRedirect('/mod/registration-blocks');
        $row = $this->row('SELECT ip, expires_at FROM registration_blocks');
        self::assertNotNull($row);
        self::assertSame('2001:db8:7:8::/64', $row['ip']);
        self::assertSame($this->clock->timestamp() + RegistrationBlocks::MAX_DAYS * 86_400, (int) $row['expires_at'], 'at most a year');
        $admin->post('/mod/registration-blocks', ['ip' => 'not an address', 'days' => '3'])->assertRedirect('/mod/registration-blocks');
        $admin->get('/mod/registration-blocks')->assertSee('That is not an address that can be blocked.');
    }

    public function testBlocksLastNoLongerThanTheBoardKeepsAddresses(): void
    {
        $this->app()->container->get(Settings::class)->save(['ip_retention_days' => 14]);
        $blocks = $this->app()->container->get(RegistrationBlocks::class);
        self::assertSame(14, $blocks->maxDays());
        $blocks->add($this->visitor(1), '198.51.100.30', 60, '');
        self::assertSame($this->clock->timestamp() + 14 * 86_400, (int) $this->scalar('SELECT expires_at FROM registration_blocks'));
        self::assertTrue($blocks->blocks('198.51.100.30'));
        self::assertTrue($blocks->blocks('::ffff:198.51.100.30'), 'the same address written as IPv6');
        self::assertFalse($blocks->blocks('198.51.100.31'));
    }

    public function testSignUpsThroughTheFormAreRefusedFromBlockedAddresses(): void
    {
        $this->app()->container->get(RegistrationBlocks::class)->add($this->visitor(1), '203.0.113.77', 5, '');
        $client = $this->newClient();
        $page = $client->get('/register');
        $this->clock->advance(Duration::fromSeconds(10));
        $client->post('/register', [...$this->signUpFields($page, 'Blocked')], ['Referer' => 'http://localhost/register', ...$this->from('203.0.113.77')])->assertRedirect('/register');
        $client->get('/register')->assertSee('New accounts cannot be registered from your network');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Blocked'"));
    }

    public function testAddressesInOneIpv6NetworkShareTheSignUpLimit(): void
    {
        foreach (range(1, 5) as $i) {
            $this->register('Rotator' . $i, '2001:db8:7:7::' . $i)->assertRedirect('/');
        }
        $this->register('Rotator6', '2001:db8:7:7:ffff::6')->assertStatus(429);
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Rotator6'"));
        $this->register('Neighbour', '2001:db8:7:8::1')->assertRedirect('/');
        $this->register('Mapped', '::ffff:192.0.2.60')->assertRedirect('/');
    }

    private function register(string $name, string $ip): \Inferno\Tests\Support\TestResponse
    {
        $client = $this->newClient();
        $page = $client->get('/register', $this->from($ip));
        $this->clock->advance(Duration::fromSeconds(10));
        return $client->post('/register', $this->signUpFields($page, $name), ['Referer' => 'http://localhost/register', ...$this->from($ip)]);
    }

    /**
     * @return array<string, string>
     */
    private function signUpFields(\Inferno\Tests\Support\TestResponse $page, string $name): array
    {
        return [
            ...$this->registrationFields($page),
            'username' => $name,
            'email' => strtolower($name) . '@example.test',
            'password' => 'A-good-passphrase-7',
            'password_confirmation' => 'A-good-passphrase-7',
            'website' => '',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function from(string $ip): array
    {
        return ['X-Forwarded-For' => $ip];
    }

    private function signInRecord(int $userId, string $ip): void
    {
        static::$db->insert('login_log', [
            'user_id' => $userId,
            'login' => (string) $this->scalar('SELECT username FROM users WHERE id = ?', [$userId]),
            'ip' => $ip,
            'user_agent' => 'InfernoTest/1.0',
            'success' => 1,
            'created_at' => $this->clock->timestamp(),
        ]);
    }

    private function startConversation(TestClient $client, string $to, string $title): int
    {
        $client->post('/conversations/add', ['recipients' => $to, 'title' => $title, 'message' => 'Visit my site'])->assertRedirect();
        return (int) $this->scalar('SELECT id FROM conversations WHERE title = ?', [$title]);
    }

    private function moderator(string $name): TestClient
    {
        $password = 'Member-pass-' . strlen($name) . '-x';
        $this->createMember($name, $password, SystemGroup::Moderator->value);
        $client = $this->newClient();
        $client->login($name, $password)->assertRedirect('/');
        return $client;
    }

    private function visitor(int $userId): \Inferno\Auth\Visitor
    {
        return $this->app()->container->get(\Inferno\Auth\ActingMember::class)->visitor($userId) ?? throw new \LogicException("No member {$userId}");
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
