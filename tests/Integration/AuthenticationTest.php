<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Auth\Totp;
use Inferno\Security\Keyring;
use Time\Duration;

final class AuthenticationTest extends IntegrationTestCase
{
    private function register(string $username, string $email, string $password = 'A-good-passphrase-7', bool $freshClient = false): \Inferno\Tests\Support\TestResponse
    {
        if ($freshClient) {
            $this->client = $this->newClient();
        }
        $page = $this->client->get('/register')->assertOk();
        $this->clock->advance(Duration::fromSeconds(10)); // humans need a moment to fill in the form
        return $this->client->post('/register', [
            ...$this->registrationFields($page),
            'username' => $username,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
            'website' => '',
        ]);
    }

    public function testRegistrationCreatesAndSignsInMember(): void
    {
        $this->register('Mira', 'mira@example.test')->assertRedirect('/');
        $user = $this->row('SELECT * FROM users WHERE username_key = ?', ['mira']);
        self::assertNotNull($user);
        self::assertSame('valid', $user['state']);
        self::assertStringStartsWith('$argon2id$', $user['password_hash']);
        $this->client->get('/')->assertSee('Welcome to the community, Mira!');
    }

    public function testConfusableAndReservedUsernamesAreRejected(): void
    {
        $this->createMember('Paypal');
        foreach (['раураl' /* Cyrillic */, 'PAYPAL', 'paypa1-x'] as $i => $name) {
            $response = $this->register($name, "spoof{$i}@example.test", freshClient: true);
            if ($name === 'paypa1-x') {
                $response->assertRedirect('/'); // genuinely different
                continue;
            }
            $response->assertRedirect('/register');
        }
        $this->register('Adrnin', 'adrnin@example.test', freshClient: true)->assertRedirect('/register');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Adrnin'"));
    }

    public function testWeakPasswordsAndBotsAreRejected(): void
    {
        $this->register('Jonas', 'jonas@example.test', 'password123')->assertRedirect('/register');
        $page = $this->client->get('/register');
        // Submitted instantly (no delay) with the honeypot filled in.
        $this->client->post('/register', [...$this->registrationFields($page), 'username' => 'Botty', 'email' => 'bot@example.test', 'password' => 'A-good-passphrase-7', 'password_confirmation' => 'A-good-passphrase-7', 'website' => 'http://spam'])->assertRedirect('/register');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Botty'"));
    }

    public function testEmailVerificationFlow(): void
    {
        $this->app()->container->get(\Inferno\Settings\Settings::class)->save(['email_verification' => true]);
        $this->register('Zoe', 'zoe@example.test')->assertRedirect('/');
        self::assertSame('email_pending', $this->scalar("SELECT state FROM users WHERE username = 'Zoe'"));
        $message = $this->mail->last();
        self::assertNotNull($message);
        self::assertSame('zoe@example.test', $message->to);
        preg_match('~/account/verify-email/([A-Za-z0-9_-]{43})~', $message->html, $m);
        $this->client->get('/account/verify-email/' . $m[1])->assertRedirect('/');
        self::assertSame('valid', $this->scalar("SELECT state FROM users WHERE username = 'Zoe'"));
        // Tokens are single use.
        $this->client->get('/account/verify-email/' . $m[1]);
        $this->client->get('/')->assertSee('invalid or has expired');
    }

    public function testLoginRotatesTheSessionAndCsrfSecret(): void
    {
        $this->client->get('/login');
        $before = [$this->client->cookies['inferno_csrf'] ?? null];
        $this->client->login('Admin', self::ADMIN_PASSWORD)->assertRedirect('/');
        self::assertNotSame($before[0], $this->client->cookies['inferno_csrf'] ?? null);
        $this->client->get('/account')->assertOk();
    }

    public function testFailedLoginsAreThrottledPerAccount(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->client->login('Admin', 'wrong-password')->assertRedirect('/login');
        }
        // Even the right password is refused while throttled.
        $this->client->login('Admin', self::ADMIN_PASSWORD)->assertRedirect('/login');
        $this->client->get('/login')->assertSee('Too many attempts');
        $this->clock->advance(Duration::fromMinutes(16));
        $this->client->login('Admin', self::ADMIN_PASSWORD)->assertRedirect('/');
        // Wrong passwords are logged; held-back attempts are not, so hammering the form writes nothing.
        self::assertSame(6, (int) $this->scalar('SELECT COUNT(*) FROM login_log WHERE success = 0'));
    }

    public function testRememberMeRestoresTheSessionAndRotatesTheToken(): void
    {
        $this->client->login('Admin', self::ADMIN_PASSWORD, remember: true)->assertRedirect('/');
        $remember = $this->client->cookies['inferno_remember'] ?? null;
        self::assertNotNull($remember);

        $fresh = $this->newClient();
        $fresh->cookies = ['inferno_remember' => $remember];
        $fresh->get('/account')->assertOk();
        self::assertNotSame($remember, $fresh->cookies['inferno_remember'] ?? null);

        // A parallel request with the just-rotated cookie is tolerated briefly (restored tabs)…
        $tab = $this->newClient();
        $tab->cookies = ['inferno_remember' => $remember];
        $tab->get('/account')->assertOk();

        // …but replaying it later means the cookie was copied: every token is revoked.
        $this->clock->advance(Duration::fromMinutes(5));
        $thief = $this->newClient();
        $thief->cookies = ['inferno_remember' => $remember];
        $thief->get('/account')->assertRedirect('/login');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM remember_tokens'));
        $fresh->get('/account')->assertOk(); // the session itself is unaffected
    }

    public function testPasswordChangeSignsOutOtherDevices(): void
    {
        $other = $this->newClient();
        $other->login('Admin', self::ADMIN_PASSWORD);
        $this->client->login('Admin', self::ADMIN_PASSWORD);
        $this->client->post('/account/security/password', [
            'current_password' => self::ADMIN_PASSWORD,
            'password' => 'Another-long-passphrase-9',
            'password_confirmation' => 'Another-long-passphrase-9',
        ])->assertRedirect('/account/security');
        $this->client->get('/account')->assertOk();
        $other->get('/account')->assertRedirect('/login');
    }

    public function testPasswordResetFlowWithoutAccountEnumeration(): void
    {
        $this->client->post('/password/forgot', ['email' => 'nobody@example.test'])->assertRedirect('/login');
        self::assertCount(0, $this->mail->messages);
        $this->client->post('/password/forgot', ['email' => 'admin@example.test'])->assertRedirect('/login');
        self::assertCount(1, $this->mail->messages);
        preg_match('~/password/reset/([A-Za-z0-9_-]{43})~', (string) $this->mail->last()?->html, $m);
        $this->client->get('/password/reset/' . $m[1])->assertOk()->assertSee('Choose a new password');
        $this->client->post('/password/reset/' . $m[1], ['password' => 'Fresh-passphrase-42', 'password_confirmation' => 'Fresh-passphrase-42'])->assertRedirect('/');
        $this->client->get('/account')->assertOk();
        $this->newClient()->login('Admin', 'Fresh-passphrase-42')->assertRedirect('/');
    }

    public function testTwoFactorEnrolmentAndLogin(): void
    {
        $this->client->login('Admin', self::ADMIN_PASSWORD);
        $page = $this->client->get('/account/two-factor')->assertOk()->assertSee('<svg');
        preg_match('/class="secret-code">([A-Z2-7 ]+)</', $page->body(), $m);
        $secret = str_replace(' ', '', $m[1]);
        $totp = new Totp();
        $code = $totp->code($secret, Totp::step($this->clock->timestamp()));

        // A session that has been open a while cannot put its own device in charge: it confirms again first.
        $this->clock->advance(Duration::fromMinutes(16));
        $this->client->post('/account/two-factor', ['action' => 'enable', 'code' => $code], ['Referer' => 'http://localhost/account/two-factor'])
            ->assertRedirect('/confirm?return=%2Faccount%2Ftwo-factor&resend=1');
        self::assertSame(0, (int) $this->scalar('SELECT totp_enabled_at FROM users WHERE id = 1'));
        $this->client->post('/confirm', ['password' => self::ADMIN_PASSWORD, 'return' => '/account/two-factor'])->assertRedirect('/account/two-factor');
        $code = $totp->code($secret, Totp::step($this->clock->timestamp()));
        $other = $this->newClient();
        $other->login('Admin', self::ADMIN_PASSWORD)->assertRedirect('/');
        $this->client->post('/account/two-factor', ['action' => 'enable', 'code' => $code])->assertRedirect('/account/two-factor');
        // Sessions that skipped the second step end.
        $other->get('/account')->assertRedirect('/login');
        $codes = $this->client->get('/account/two-factor')->body();
        preg_match_all('/<li>([a-z2-7]{5}-[a-z2-7]{5})<\/li>/', $codes, $recovery);
        self::assertCount(10, $recovery[1]);
        $stored = (string) $this->scalar('SELECT totp_secret FROM users WHERE id = 1');
        self::assertStringNotContainsString($secret, $stored, 'The TOTP secret must be stored encrypted.');
        self::assertSame($secret, new Keyring(self::KEY)->decrypt('totp', $stored));

        // Fresh device: the password alone is not enough.
        $device = $this->newClient();
        $device->login('Admin', self::ADMIN_PASSWORD)->assertRedirect('/login/two-factor');
        $device->get('/account')->assertRedirect('/login');
        // The code that enabled 2FA cannot be replayed.
        $device->post('/login/two-factor', ['code' => $code])->assertRedirect('/login/two-factor');
        $this->clock->advance(Duration::fromSeconds(30));
        $device->post('/login/two-factor', ['code' => $totp->code($secret, Totp::step($this->clock->timestamp()))])->assertRedirect('/');
        $device->get('/account')->assertOk();

        // Recovery codes work exactly once.
        $laptop = $this->newClient();
        $laptop->login('Admin', self::ADMIN_PASSWORD);
        $laptop->post('/login/two-factor', ['code' => $recovery[1][0]])->assertRedirect('/');
        $laptop->get('/')->assertSee('You signed in with a recovery code; 9 are left.');
        $tablet = $this->newClient();
        $tablet->login('Admin', self::ADMIN_PASSWORD);
        $tablet->post('/login/two-factor', ['code' => $recovery[1][0]])->assertRedirect('/login/two-factor');
    }
}
