<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Auth\TwoFactorService;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\PushReceiver;
use Inferno\Tests\Support\TestClient;
use Inferno\User\UserRepository;
use Time\Duration;

/**
 * Who keeps an account: a password reset as the first proof of the address
 * takes it back from whoever registered with it before, new ways in wait
 * until the account is active, and signing out (here, everywhere else, or by
 * an administrator) ends every way in, push subscriptions included.
 */
final class AccountRecoveryTest extends ForumTestCase
{
    public function testAResetAsTheFirstProofRemovesWaysInSetUpBefore(): void
    {
        // Someone signs up with an address that is not theirs (the board does not ask for confirmation)…
        $intruder = $this->newClient();
        $this->createMember('Mira', 'Intruder-pass-77', confirmed: false);
        $intruder->login('Mira', 'Intruder-pass-77')->assertRedirect('/');
        $id = $this->userId('Mira');
        $this->plantWaysIn($id);

        // …and the owner of the address resets the password.
        $owner = $this->newClient();
        $owner->post('/password/forgot', ['email' => 'mira@example.test'])->assertRedirect('/login');
        $owner->post('/password/reset/' . $this->resetToken(), ['password' => 'Owners-pass-2024', 'password_confirmation' => 'Owners-pass-2024'])->assertRedirect('/');
        $owner->get('/')->assertSee('As your e-mail address had not been confirmed before');

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM passkeys WHERE user_id = ?', [$id]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_identities WHERE user_id = ?', [$id]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM api_keys WHERE user_id = ? AND revoked_at = 0', [$id]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM totp_recovery_codes WHERE user_id = ?', [$id]));
        self::assertSame(0, (int) $this->scalar('SELECT totp_enabled_at FROM users WHERE id = ?', [$id]));
        self::assertGreaterThan(0, (int) $this->scalar('SELECT email_confirmed_at FROM users WHERE id = ?', [$id]));
        $intruder->get('/account')->assertRedirect('/login');
        $owner->get('/account')->assertOk();
    }

    public function testAResetOfAConfirmedAddressKeepsEverything(): void
    {
        $this->memberClient('Mira');
        $id = $this->userId('Mira');
        $this->plantWaysIn($id);

        $owner = $this->newClient();
        $owner->post('/password/forgot', ['email' => 'mira@example.test']);
        // Two-step verification stays on: the member signs in with it afterwards.
        $owner->post('/password/reset/' . $this->resetToken(), ['password' => 'Owners-pass-2024', 'password_confirmation' => 'Owners-pass-2024'])->assertRedirect('/login');
        $owner->get('/login')->assertSee('Your password has been changed. Sign in with it now.');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM passkeys WHERE user_id = ?', [$id]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_identities WHERE user_id = ?', [$id]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM api_keys WHERE user_id = ? AND revoked_at = 0', [$id]));
        self::assertGreaterThan(0, (int) $this->scalar('SELECT totp_enabled_at FROM users WHERE id = ?', [$id]));
    }

    public function testNewWaysInWaitUntilTheAccountIsActive(): void
    {
        $this->settings()->save(['email_verification' => true]);
        $client = $this->newClient();
        $this->register($client);
        self::assertSame('email_pending', $this->scalar("SELECT state FROM users WHERE username = 'Newbie'"));

        $client->get('/account/two-factor')->assertOk()->assertSee('You can set this up once your account is active')->assertDontSee('class="secret-code"');
        $client->post('/account/two-factor', ['action' => 'enable', 'code' => '123456', 'current_password' => 'Sturdy-orchid-9417'])->assertStatus(403);
        $client->postJson('/account/passkeys/options', ['current_password' => 'Sturdy-orchid-9417'])->assertStatus(403);
        $client->postJson('/account/passkeys', ['credential' => [], 'name' => 'Key'])->assertStatus(403);
    }

    public function testAResetDoesNotSkipTheApprovalQueue(): void
    {
        $this->settings()->save(['email_verification' => true, 'approve_registrations' => true]);
        $client = $this->newClient();
        $this->register($client);

        $owner = $this->newClient();
        $owner->post('/password/forgot', ['email' => 'newbie@example.test']);
        $owner->post('/password/reset/' . $this->resetToken(), ['password' => 'Owners-pass-2024', 'password_confirmation' => 'Owners-pass-2024'])->assertRedirect('/');
        self::assertSame('moderated', $this->scalar("SELECT state FROM users WHERE username = 'Newbie'"), 'The address is proved; the account still waits for approval.');
        self::assertGreaterThan(0, (int) $this->scalar("SELECT email_confirmed_at FROM users WHERE username = 'Newbie'"));
    }

    public function testResetLinksOnlyWorkForTheAddressTheyWereSentTo(): void
    {
        $this->memberClient('Mira');
        $id = $this->userId('Mira');
        $this->newClient()->post('/password/forgot', ['email' => 'mira@example.test']);
        $token = $this->resetToken();

        // An administrator gives the account another address: the old one's link is worthless,
        // and the new address is not confirmed until the member proves it.
        $this->adminClient()->post("/admin/members/{$id}", ['username' => 'Mira', 'email' => 'mira@new.example', 'state' => 'valid', 'primary_group_id' => '2'])->assertRedirect("/admin/members/{$id}");
        self::assertSame(0, (int) $this->scalar('SELECT email_confirmed_at FROM users WHERE id = ?', [$id]));
        $stranger = $this->newClient();
        $stranger->get('/password/reset/' . $token)->assertSee('This password reset link is invalid or has expired.');
        $stranger->post('/password/reset/' . $token, ['password' => 'Strangers-pass-1', 'password_confirmation' => 'Strangers-pass-1'])->assertRedirect();
        $this->newClient()->login('Mira', 'Strangers-pass-1')->assertRedirect('/login');
    }

    public function testPushSubscriptionsEndWithTheBrowserTheyWereMadeIn(): void
    {
        $phone = $this->memberClient('Mira');
        $laptop = $this->newClient();
        $laptop->login('Mira', 'Member-pass-4-x')->assertRedirect('/');
        $id = $this->userId('Mira');
        $phoneBrowser = new PushReceiver('https://fcm.googleapis.com/fcm/send/phone');
        $laptopBrowser = new PushReceiver('https://updates.push.services.mozilla.com/wpush/v2/laptop');
        $phone->postJson('/account/push', ['subscription' => $phoneBrowser->subscription()])->assertOk();
        $laptop->postJson('/account/push', ['subscription' => $laptopBrowser->subscription()])->assertOk();
        // One made in a browser without the cookie that names it.
        static::$db->insert('push_subscriptions', [
            'user_id' => $id, 'endpoint' => 'https://fcm.googleapis.com/fcm/send/old', 'endpoint_hash' => hash('sha256', 'https://fcm.googleapis.com/fcm/send/old'),
            'public_key' => 'x', 'auth_secret' => 'y', 'device' => '', 'created_at' => $this->clock->timestamp(),
        ]);
        self::assertSame(3, $this->subscriptionCount($id));

        // Signing out on the phone ends the phone's subscription only.
        $phone->post('/logout')->assertRedirect('/');
        self::assertSame(2, $this->subscriptionCount($id));
        self::assertNull($this->row('SELECT id FROM push_subscriptions WHERE endpoint = ?', [$phoneBrowser->endpoint]));

        // "Sign out everywhere else" from the laptop keeps the laptop's alone.
        $laptop->post('/account/security/sessions/revoke', ['all' => '1'])->assertRedirect('/account/security');
        self::assertSame([$laptopBrowser->endpoint], static::$db->column('SELECT endpoint FROM push_subscriptions WHERE user_id = ?', [$id]));
    }

    public function testOnlyFullAdministratorsResetAnotherMembersSecondStep(): void
    {
        $this->memberClient('Jonas');
        $jonasId = $this->userId('Jonas');
        $jonas = $this->newClient();
        $jonas->login('Jonas', 'Member-pass-5-x');
        $this->enableTwoStep($jonasId);
        $manager = $this->delegate('Mira', ['admin.access', 'admin.members']);

        $manager->post("/admin/members/{$jonasId}/reset-two-factor")->assertStatus(403);
        $manager->get("/admin/members/{$jonasId}")->assertOk()->assertSee('Only full administrators can turn off')->assertDontSee('/reset-two-factor"');
        self::assertGreaterThan(0, (int) $this->scalar('SELECT totp_enabled_at FROM users WHERE id = ?', [$jonasId]));

        $admin = $this->adminClient();
        $this->enableTwoStep(1);
        $admin->post('/admin/members/1/reset-two-factor')->assertRedirect('/admin/members/1');
        self::assertGreaterThan(0, (int) $this->scalar('SELECT totp_enabled_at FROM users WHERE id = 1'), 'Not on their own account.');

        $admin->post("/admin/members/{$jonasId}/reset-two-factor")->assertRedirect("/admin/members/{$jonasId}");
        self::assertSame(0, (int) $this->scalar('SELECT totp_enabled_at FROM users WHERE id = ?', [$jonasId]));
        $jonas->get('/account')->assertRedirect('/login');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM sessions WHERE user_id = ?', [$jonasId]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM known_browsers WHERE user_id = ?', [$jonasId]));
        // On the member's case file, too.
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'member_reset_2fa' AND content_user_id = ?", [$jonasId]));
    }

    public function testCodesThatCannotBeCheckedAreExplained(): void
    {
        $mira = $this->memberClient('Mira');
        $id = $this->userId('Mira');
        // Stored under another secret key: it no longer opens.
        $codes = $this->enableTwoStep($id);
        $mira->post('/account/two-factor', ['action' => 'regenerate', 'current_password' => 'Member-pass-4-x', 'code' => '123456'])->assertRedirect();
        $mira->get('/account/two-factor')->assertSee('the board’s secret key changed');

        $device = $this->newClient();
        $device->login('Mira', 'Member-pass-4-x')->assertRedirect('/login/two-factor');
        $device->post('/login/two-factor', ['code' => '654321'])->assertRedirect('/login/two-factor');
        $device->get('/login/two-factor')->assertSee('Use one of your recovery codes');
        $device->post('/login/two-factor', ['code' => $codes[0]])->assertRedirect('/');
    }

    private function register(TestClient $client): void
    {
        $page = $client->get('/register')->assertOk();
        $this->clock->advance(Duration::fromSeconds(10));
        $client->post('/register', [
            ...$this->registrationFields($page),
            'username' => 'Newbie', 'email' => 'newbie@example.test', 'password' => 'Sturdy-orchid-9417', 'password_confirmation' => 'Sturdy-orchid-9417', 'website' => '',
        ])->assertRedirect('/');
    }

    /** A passkey, a connected provider, an API key and two-step verification. */
    private function plantWaysIn(int $userId): void
    {
        static::$db->insert('passkeys', [
            'user_id' => $userId, 'credential_id' => 'cred', 'credential_hash' => hash('sha256', "cred-{$userId}"), 'public_key' => 'pk', 'algorithm' => -7,
            'name' => 'Phone', 'backup_eligible' => false, 'backed_up' => false, 'created_at' => $this->clock->timestamp(),
        ]);
        static::$db->insert('user_identities', ['provider_id' => 1, 'subject' => "subject-{$userId}", 'user_id' => $userId, 'email' => '', 'created_at' => $this->clock->timestamp()]);
        $this->app()->container->get(ApiKeys::class)->create('Script', $userId, [ApiScope::Read], 0, $userId, selfService: true);
        $this->enableTwoStep($userId);
    }

    /**
     * @return list<string> recovery codes
     */
    private function enableTwoStep(int $userId): array
    {
        static::$db->update('users', ['totp_secret' => 'not-readable', 'totp_enabled_at' => $this->clock->timestamp()], ['id' => $userId]);
        return $this->app()->container->get(TwoFactorService::class)->regenerateRecoveryCodes($userId);
    }

    private function resetToken(): string
    {
        preg_match('~/password/reset/([A-Za-z0-9_-]{43})~', (string) $this->mail->last()?->html, $m);
        self::assertArrayHasKey(1, $m, 'A reset link was sent.');
        return $m[1];
    }

    private function subscriptionCount(int $userId): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?', [$userId]);
    }

    /**
     * A member who additionally belongs to a group holding only the given global permissions.
     *
     * @param list<string> $permissions
     */
    private function delegate(string $name, array $permissions): TestClient
    {
        $client = $this->memberClient($name);
        $groupId = static::$db->insert('user_groups', [
            'title' => "Delegates {$name}", 'display_priority' => 10, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp(),
        ]);
        $container = $this->app()->container;
        $container->get(PermissionService::class)->saveEntries($groupId, 0, array_fill_keys($permissions, PermissionValue::Allow));
        $container->get(UserRepository::class)->setGroups($this->userId($name), 2, [$groupId]);
        return $client;
    }

    private function settings(): Settings
    {
        return $this->app()->container->get(Settings::class);
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
