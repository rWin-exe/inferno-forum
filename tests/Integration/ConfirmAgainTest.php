<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Auth\Totp;
use Inferno\Http\Middleware\RequireAdmin;
use Inferno\Http\Middleware\RequireRecentConfirmation;
use Inferno\Routing\Router;
use Inferno\Security\Keyring;
use Inferno\Tests\Support\SoftwareAuthenticator;
use Time\Duration;

/**
 * "Confirm it's you" before the Admin control panel and changes to how an
 * account is reached, once the sign-in or the last confirmation is older than
 * the board allows.
 */
final class ConfirmAgainTest extends ForumTestCase
{
    public function testEveryAdminRouteAndEveryWayIntoAnAccountAsksForIt(): void
    {
        $router = $this->app()->container->get(Router::class);
        $sensitive = [
            'account.username', 'account.email', 'account.password', 'account.security', 'account.password-link', 'account.sessions.revoke',
            'account.sign-in-alerts', 'account.two-factor', 'account.two-factor.update', 'account.passkeys.options', 'account.passkeys.add',
            'account.passkeys.rename', 'account.passkeys.delete', 'account.api-keys', 'account.api-keys.create', 'account.api-keys.revoke',
            'account.providers.connect', 'account.providers.disconnect', 'account.export', 'account.delete',
        ];
        $unprotected = [];
        $found = [];
        foreach ($router->describe() as $route) {
            if (str_starts_with($route['path'], '/admin') && !in_array(RequireAdmin::class, $route['middleware'], true)) {
                $unprotected[] = $route['path'];
            }
            if (in_array($route['name'], $sensitive, true)) {
                $found[] = $route['name'];
                if (!in_array(RequireRecentConfirmation::class, $route['middleware'], true)) {
                    $unprotected[] = $route['name'];
                }
            }
        }
        self::assertSame([], $unprotected);
        sort($sensitive);
        sort($found);
        self::assertSame($sensitive, array_values(array_unique($found)), 'every route in the list exists');
    }

    public function testSigningInCountsAndTheWindowSlidesWithUse(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin')->assertOk();
        // Each protected page starts the 15 minutes again.
        foreach ([10, 10, 10] as $minutes) {
            $this->clock->advance(Duration::fromMinutes($minutes));
            $admin->get('/admin/settings')->assertOk();
        }
        // Left alone for longer: it asks again, and comes back to the page after.
        $this->clock->advance(Duration::fromMinutes(16));
        $admin->get('/admin/settings?group=accounts')->assertRedirect('/confirm?return=%2Fadmin%2Fsettings%3Fgroup%3Daccounts');
        $page = $admin->get('/confirm?return=%2Fadmin%2Fsettings')->assertOk();
        $page->assertSee('Confirm it is you')->assertSee('more than 15 minutes ago')->assertSee('name="password"')->assertDontSee('Send me a link by e-mail');
        $admin->post('/confirm', ['password' => self::ADMIN_PASSWORD, 'return' => '/admin/settings?group=accounts'])->assertRedirect('/admin/settings?group=accounts');
        $admin->get('/admin/settings')->assertOk();

        // The board sets how long it lasts.
        $admin->post('/admin/settings', ['confirmation_minutes' => '60'])->assertRedirect();
        $this->clock->advance(Duration::fromMinutes(45));
        $admin->get('/admin')->assertOk();
        // Pages outside the protected parts neither need nor extend it.
        $this->clock->advance(Duration::fromMinutes(61));
        $admin->get('/')->assertOk();
        $admin->get('/admin')->assertRedirect('/confirm');
    }

    public function testWrongPasswordsAreRefusedAndCounted(): void
    {
        $mira = $this->memberClient('Mira');
        $this->clock->advance(Duration::fromMinutes(16));
        $mira->follow($mira->post('/confirm', ['password' => 'wrong', 'return' => '/account/security'], ['Referer' => 'http://localhost/confirm?return=%2Faccount%2Fsecurity']))
            ->assertSee('Your current password is incorrect.');
        for ($i = 2; $i <= 10; $i++) {
            $mira->post('/confirm', ['password' => 'wrong-' . $i], ['Referer' => 'http://localhost/confirm']);
        }
        $mira->post('/confirm', ['password' => 'Member-pass-4-x'])->assertStatus(429);
        $mira->get('/account/security')->assertRedirect('/confirm');
    }

    public function testItGoesBackOnlyToPagesOfThisBoard(): void
    {
        $mira = $this->memberClient('Mira');
        $this->clock->advance(Duration::fromMinutes(16));
        foreach (['//evil.example/x', 'https://evil.example/', "/\t/evil.example", '/confirm?return=/admin'] as $return) {
            $this->confirmAgainWith($mira, $return)->assertRedirect('/account');
            $this->clock->advance(Duration::fromMinutes(16));
        }
        // Already confirmed: the page sends the member straight on.
        $this->confirmAgain($mira, 'Member-pass-4-x');
        $mira->get('/confirm?return=%2Faccount%2Fprivacy')->assertRedirect('/account/privacy');
    }

    public function testScriptsAreToldWhereToConfirm(): void
    {
        $admin = $this->adminClient();
        $this->clock->advance(Duration::fromMinutes(16));
        $answer = $admin->postJson('/account/passkeys/options')->assertStatus(403)->json();
        self::assertSame('Confirm it is you first.', $answer['error']);
        self::assertStringStartsWith('/confirm', (string) $answer['confirm']);
    }

    public function testRememberMeDoesNotCountAsConfirming(): void
    {
        $laptop = $this->newClient();
        $laptop->login('Admin', self::ADMIN_PASSWORD, remember: true)->assertRedirect('/');
        $remember = array_filter($laptop->cookies, static fn (string $name): bool => str_contains($name, 'remember'), ARRAY_FILTER_USE_KEY);
        self::assertNotEmpty($remember);

        // A new session from the cookie alone: signed in, but not confirmed.
        $resumed = $this->newClient();
        $resumed->cookies = $remember;
        $resumed->get('/')->assertOk()->assertSee('data-alerts-trigger');
        $resumed->get('/admin')->assertRedirect('/confirm?return=%2Fadmin');
    }

    public function testAnAuthenticatorCodeConfirmsButARecoveryCodeDoesNot(): void
    {
        $mira = $this->memberClient('Mira');
        $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
        $keyring = $this->app()->container->get(Keyring::class);
        static::$db->execute("UPDATE users SET totp_secret = ?, totp_enabled_at = ? WHERE username = 'Mira'", [$keyring->encrypt('totp', $secret), $this->clock->timestamp()]);
        $this->clock->advance(Duration::fromMinutes(16));

        $mira->get('/confirm')->assertOk()->assertSee('Code from your authenticator app');
        $mira->follow($mira->post('/confirm', ['method' => 'code', 'code' => 'abcde-fghij'], ['Referer' => 'http://localhost/confirm']))->assertSee('That code is not valid');
        $code = new Totp()->code($secret, Totp::step($this->clock->timestamp()));
        $mira->post('/confirm', ['method' => 'code', 'code' => $code, 'return' => '/account/two-factor'])->assertRedirect('/account/two-factor');
        $mira->get('/account/two-factor')->assertOk();
    }

    public function testAPasskeyConfirmsOnlyForItsOwnAccount(): void
    {
        $mira = $this->memberClient('Mira');
        $miraKey = new SoftwareAuthenticator();
        $options = $mira->postJson('/account/passkeys/options')->assertOk()->json()['publicKey'];
        $mira->postJson('/account/passkeys', ['name' => 'Phone', 'credential' => $miraKey->create($options)])->assertOk();
        $jonas = $this->memberClient('Jonas');
        $jonasKey = new SoftwareAuthenticator();
        $options = $jonas->postJson('/account/passkeys/options')->assertOk()->json()['publicKey'];
        $jonas->postJson('/account/passkeys', ['name' => 'Laptop', 'credential' => $jonasKey->create($options)])->assertOk();
        $this->clock->advance(Duration::fromMinutes(16));

        $mira->get('/confirm')->assertOk()->assertSee('Confirm with a passkey');
        $options = $mira->postJson('/confirm/passkey/options')->assertOk()->json()['publicKey'];
        $mira->postJson('/confirm/passkey', ['credential' => $jonasKey->get($options)])->assertStatus(422)->assertSee('belongs to another account');
        $options = $mira->postJson('/confirm/passkey/options')->assertOk()->json()['publicKey'];
        self::assertSame('/account/privacy', $mira->postJson('/confirm/passkey', ['credential' => $miraKey->get($options), 'return' => '/account/privacy'])->assertOk()->json()['redirect']);
        $mira->get('/account/security')->assertOk();
    }

    public function testAccountsWithAPasswordGetNoLinkByEmail(): void
    {
        $mira = $this->memberClient('Mira');
        $this->clock->advance(Duration::fromMinutes(16));
        $mira->get('/confirm')->assertOk()->assertDontSee('Send me a link by e-mail');
        $mira->post('/confirm/email')->assertStatus(404);
    }

    private function confirmAgainWith(\Inferno\Tests\Support\TestClient $client, string $return): \Inferno\Tests\Support\TestResponse
    {
        return $client->post('/confirm', ['password' => 'Member-pass-4-x', 'return' => $return]);
    }
}
