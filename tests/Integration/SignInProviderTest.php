<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Auth\ActingMember;
use Inferno\Auth\Oidc\Identities;
use Inferno\Auth\Oidc\OidcHttp;
use Inferno\Auth\Oidc\ProviderKind;
use Inferno\Auth\Oidc\Providers;
use Inferno\Invitation\Invitations;
use Inferno\Kernel\Application;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Privacy\AccountEraser;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\BoardDirectory;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestOidcProvider;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Time\Duration;

/**
 * Signing in with an OpenID Connect provider, against a provider that runs
 * in the test process and checks what a real one checks (client secret,
 * single-use codes, the redirect address and PKCE).
 */
final class SignInProviderTest extends ForumTestCase
{
    private TestOidcProvider $idp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->idp = new TestOidcProvider($this->clock);
    }

    protected function prepare(Application $app): Application
    {
        $app->container->instance(OidcHttp::class, $this->idp);
        return $app;
    }

    public function testAdministratorsAddProvidersAfterTheirConfigurationIsChecked(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/sign-in')->assertOk()->assertSee('/admin/sign-in/new/oidc');
        $admin->get('/admin/sign-in/new/oidc')->assertOk()->assertSee('http://localhost/auth/oidc/callback')->assertSee('First, at the provider');
        $back = ['Referer' => 'http://localhost/admin/sign-in/new/oidc'];

        $this->idp->outage = 503;
        $admin->post('/admin/sign-in', $this->form(), $back)->assertRedirect('/admin/sign-in/new/oidc');
        $admin->get('/admin/sign-in/new/oidc')->assertSee('No usable OpenID Connect configuration was found');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM auth_providers'));

        $this->idp->outage = 200;
        foreach ([
            ['issuer' => 'http://id.example.test'],
            ['issuer' => TestOidcProvider::ISSUER . '?tenant=1'],
            ['client_secret' => ''],
            ['name' => str_repeat('n', 41)],
            ['client_id' => ''],
        ] as $bad) {
            $admin->post('/admin/sign-in', [...$this->form(), ...$bad], $back)->assertRedirect('/admin/sign-in/new/oidc');
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM auth_providers'));

        $admin->post('/admin/sign-in', $this->form(['issuer' => TestOidcProvider::ISSUER . '/', 'scopes' => 'email profile']))->assertRedirect('/admin/sign-in/');
        $row = $this->row('SELECT * FROM auth_providers');
        self::assertNotNull($row);
        self::assertSame([TestOidcProvider::ISSUER, 'openid email profile', TestOidcProvider::CLIENT_ID], [$row['issuer'], $row['scopes'], $row['client_id']]);
        self::assertStringNotContainsString(TestOidcProvider::SECRET, (string) $row['client_secret'], 'the secret is stored encrypted');
        $provider = $this->providers()->find((int) $row['id']);
        self::assertNotNull($provider);
        self::assertSame(TestOidcProvider::SECRET, $this->providers()->secret($provider));

        $edit = $admin->get('/admin/sign-in/' . $provider->id)->assertOk()->assertSee('Check connection');
        $edit->assertDontSee(TestOidcProvider::SECRET);
        $admin->post("/admin/sign-in/{$provider->id}/check")->assertRedirect();
        $admin->get('/admin/sign-in/' . $provider->id)->assertSee('1 signing key the board can use');

        // Logged, without the secret.
        self::assertSame(['sign_in_provider_create'], static::$db->column("SELECT action FROM admin_log WHERE target_type = 'sign_in_provider' ORDER BY id"));
        self::assertSame(0, $this->secretsInLog());
    }

    public function testOnlyFullAdministratorsManageProviders(): void
    {
        $helper = $this->createMember('Helper', 'Member-pass-6-x');
        $group = static::$db->insert('user_groups', ['title' => 'Settings helpers', 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => true, 'created_at' => $this->clock->timestamp()]);
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries($group, 0, ['admin.access' => PermissionValue::Allow, 'admin.settings' => PermissionValue::Allow]);
        $this->app()->container->get(UserRepository::class)->setGroups($helper->id, SystemGroup::Registered->value, [$group]);
        $permissions->rebuildAll();
        $client = $this->newClient();
        $client->login('Helper', 'Member-pass-6-x');
        $client->get('/admin/sign-in')->assertStatus(403);
        $client->post('/admin/sign-in', $this->form())->assertStatus(403);
        $this->memberClient('Jonas')->get('/admin/sign-in')->assertStatus(403);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM auth_providers'));
    }

    public function testMembersConnectAProviderAndSignInWithIt(): void
    {
        $id = $this->addProvider();
        $mira = $this->memberClient('Mira');
        $mira->get('/account/security')->assertOk()->assertSee('Connect Example ID');

        // Signed in a while ago: connecting waits until Mira confirms it is her.
        $this->clock->advance(Duration::fromMinutes(16));
        $mira->post("/account/security/providers/{$id}/connect", [], ['Referer' => 'http://localhost/account/security'])->assertRedirect('/confirm?return=%2Faccount%2Fsecurity&resend=1');
        $this->confirmAgain($mira, 'Member-pass-4-x');
        $page = $mira->post("/account/security/providers/{$id}/connect")->assertOk()->assertSee('Continue to Example ID');
        $authorize = $this->authorizationUrl($page->body());

        $callback = $mira->get($this->idp->approve($authorize, 'mira-at-idp', ['email' => 'mira@idp.example.test', 'email_verified' => true]));
        $callback->assertRedirect('/account/security');
        $mira->follow($callback)->assertSee('Example ID is now connected');
        self::assertSame('mira-at-idp', $this->scalar('SELECT subject FROM user_identities WHERE user_id = ?', [$this->userId('Mira')]));
        self::assertStringContainsString('Example ID was connected', (string) $this->mail->last()?->subject);

        // A guest signs in with it.
        $guest = $this->newClient();
        $start = $guest->get("/auth/oidc/{$id}?remember=1")->assertRedirect(TestOidcProvider::ISSUER . '/authorize?');
        $signedIn = $guest->get($this->idp->approve($start->location(), 'mira-at-idp'));
        $signedIn->assertRedirect('/');
        $guest->get('/account/security')->assertOk()->assertSee('Mira');
        self::assertSame('Example ID', $this->scalar("SELECT login FROM login_log WHERE reason = 'provider' ORDER BY id DESC"));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM remember_tokens WHERE user_id = ?', [$this->userId('Mira')]), 'remember me was asked for');

        // The token exchange used Basic authentication, the PKCE verifier and the registered address.
        $exchange = array_values(array_filter($this->idp->requests, static fn (array $r): bool => $r[0] === 'POST'));
        self::assertCount(2, $exchange);
        self::assertSame(BoardDirectory::url() . '/auth/oidc/callback', $exchange[1][2]['redirect_uri']);
        self::assertArrayNotHasKey('client_secret', $exchange[1][2]);
        self::assertStringStartsWith('Basic ', $exchange[1][3]['Authorization']);
    }

    public function testAnAccountCanOnlyBeConnectedOnce(): void
    {
        $id = $this->addProvider();
        $this->identities()->link($id, 'shared-subject', $this->createMember('Owner')->id, '');
        $mira = $this->memberClient('Mira');

        $page = $mira->post("/account/security/providers/{$id}/connect")->assertOk();
        $mira->follow($mira->get($this->idp->approve($this->authorizationUrl($page->body()), 'shared-subject')))->assertSee('already connected to another member');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_identities WHERE user_id = ?', [$this->userId('Mira')]));

        $page = $mira->post("/account/security/providers/{$id}/connect")->assertOk();
        $mira->follow($mira->get($this->idp->approve($this->authorizationUrl($page->body()), 'mira-1')))->assertSee('is now connected');
        $page = $mira->post("/account/security/providers/{$id}/connect")->assertOk();
        $mira->follow($mira->get($this->idp->approve($this->authorizationUrl($page->body()), 'mira-2')))->assertSee('Another Example ID account is already connected');
        $page = $mira->post("/account/security/providers/{$id}/connect")->assertOk();
        $mira->follow($mira->get($this->idp->approve($this->authorizationUrl($page->body()), 'mira-1')))->assertSee('was already connected');
        self::assertSame(['mira-1'], static::$db->column('SELECT subject FROM user_identities WHERE user_id = ?', [$this->userId('Mira')]));
    }

    public function testPeopleWithoutAnAccountAreTurnedAwayUnlessSignUpsAreAllowed(): void
    {
        $id = $this->addProvider(['allow_registration' => false]);
        $guest = $this->newClient();
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->follow($guest->get($this->idp->approve($start->location(), 'stranger', ['email' => 'new@example.test', 'email_verified' => true])))
            ->assertSee('No account here is connected to that Example ID account');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM users WHERE email = 'new@example.test'"));
        $guest->get('/auth/oidc/signup')->assertRedirect('/login');
    }

    public function testSigningUpWithAnAddressTheProviderConfirmed(): void
    {
        $id = $this->addProvider();
        $guest = $this->newClient();
        $guest->get('/register')->assertOk()->assertSee('Sign up with Example ID');
        $start = $guest->get("/auth/oidc/{$id}");
        $back = $guest->get($this->idp->approve($start->location(), 'newcomer', ['email' => 'Nova@Example.test', 'email_verified' => true, 'preferred_username' => 'nova@idp']));
        $back->assertRedirect('/auth/oidc/signup');
        $form = $guest->get('/auth/oidc/signup')->assertOk()->assertSee('nova@example.test')->assertSee('Example ID confirmed this address');
        self::assertStringContainsString('value="nova"', $form->body(), 'the part before the @ is suggested as the name');

        $guest->post('/auth/oidc/signup', ['username' => 'Nova', 'email' => 'attacker@example.test'])->assertRedirect('/');
        $user = $this->row("SELECT id, email, password_hash, state, email_verified_at, email_confirmed_at FROM users WHERE username = 'Nova'");
        self::assertNotNull($user);
        self::assertSame(['nova@example.test', '', 'valid'], [$user['email'], $user['password_hash'], $user['state']], 'the address the provider vouched for, and no password');
        self::assertGreaterThan(0, (int) $user['email_verified_at']);
        self::assertGreaterThan(0, (int) $user['email_confirmed_at'], 'a provider vouching for the address confirms it');
        self::assertSame('newcomer', $this->scalar('SELECT subject FROM user_identities WHERE user_id = ?', [(int) $user['id']]));
        $guest->get('/account/security')->assertOk()->assertSee('Set a password')->assertDontSee('Change password');

        // The pending sign-up is used up.
        $guest->get('/auth/oidc/signup')->assertRedirect('/login');
    }

    public function testSigningUpWithAnUnconfirmedAddressAsksForOneAndConfirmsIt(): void
    {
        $this->app()->container->get(Settings::class)->save(['email_verification' => true]);
        $id = $this->addProvider();
        $guest = $this->newClient();
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->get($this->idp->approve($start->location(), 'unverified', ['email' => 'maybe@example.test', 'email_verified' => false]))->assertRedirect('/auth/oidc/signup');
        $guest->get('/auth/oidc/signup')->assertOk()->assertSee('name="email"');

        $guest->post('/auth/oidc/signup', ['username' => 'Maybe', 'email' => 'chosen@example.test'])->assertRedirect('/');
        self::assertSame(['chosen@example.test', 'email_pending'], array_values($this->row("SELECT email, state FROM users WHERE username = 'Maybe'") ?? []));
        self::assertSame('chosen@example.test', $this->mail->last()?->to);
    }

    public function testAnAddressInUseIsNeverJoinedToThatAccount(): void
    {
        $id = $this->addProvider();
        $this->createMember('Mira');
        $guest = $this->newClient();
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->follow($guest->get($this->idp->approve($start->location(), 'impostor', ['email' => 'mira@example.test', 'email_verified' => true])))
            ->assertSee('already exists');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_identities'));
        $guest->get('/account/security')->assertRedirect('/login');
    }

    public function testTwoStepVerificationStillApplies(): void
    {
        $id = $this->addProvider();
        $mira = $this->createMember('Mira');
        $this->identities()->link($id, 'mira-at-idp', $mira->id, '');
        static::$db->execute('UPDATE users SET totp_secret = ?, totp_enabled_at = ? WHERE id = ?', ['set-up', $this->clock->timestamp(), $mira->id]);

        $guest = $this->newClient();
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->get($this->idp->approve($start->location(), 'mira-at-idp'))->assertRedirect('/login/two-factor');
        $guest->get('/account/security')->assertRedirect('/login');
    }

    public function testDisabledMembersCannotSignInThroughAProvider(): void
    {
        $id = $this->addProvider();
        $mira = $this->createMember('Mira');
        $this->identities()->link($id, 'mira-at-idp', $mira->id, '');
        static::$db->execute("UPDATE users SET state = 'disabled' WHERE id = ?", [$mira->id]);

        $guest = $this->newClient();
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->get($this->idp->approve($start->location(), 'mira-at-idp'))->assertRedirect('/login');
        $guest->get('/account/security')->assertRedirect('/login');
        self::assertSame('provider_disabled', $this->scalar('SELECT reason FROM login_log WHERE user_id = ? ORDER BY id DESC', [$mira->id]));
    }

    public function testACallbackOnlyWorksOnceAndInTheBrowserThatStartedIt(): void
    {
        $id = $this->addProvider();
        $this->identities()->link($id, 'mira-at-idp', $this->createMember('Mira')->id, '');
        $victim = $this->newClient();
        $attacker = $this->newClient();

        // A callback link someone else started does nothing here.
        $start = $attacker->get("/auth/oidc/{$id}");
        $callback = $this->idp->approve($start->location(), 'mira-at-idp');
        $victim->follow($victim->get($callback))->assertSee('took too long or was already finished');
        $victim->get('/account/security')->assertRedirect('/login');

        // Used once, it is gone.
        $attacker->get($callback)->assertRedirect('/');
        $replay = $this->newClient();
        $replay->get("/auth/oidc/{$id}");
        $replay->get($callback)->assertRedirect('/login');
    }

    public function testFailuresAtTheProviderAreReported(): void
    {
        $id = $this->addProvider();
        $this->identities()->link($id, 'mira-at-idp', $this->createMember('Mira')->id, '');

        $guest = $this->newClient();
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->follow($guest->get($this->idp->deny($start->location())))->assertSee('Signing in with Example ID was cancelled');

        foreach ([['nonce' => 'another'], ['aud' => 'another-client'], ['iss' => 'https://evil.example.test'], ['exp' => 1]] as $tamper) {
            $this->idp->tamper = $tamper;
            $start = $guest->get("/auth/oidc/{$id}");
            $guest->follow($guest->get($this->idp->approve($start->location(), 'mira-at-idp')))->assertSee('Signing in with Example ID did not work');
            $guest->get('/account/security')->assertRedirect('/login');
        }
        $this->idp->tamper = [];

        // One that promises to name itself in every answer (RFC 9207) has to.
        $this->idp->discovery = ['authorization_response_iss_parameter_supported' => true];
        $this->cache->delete('oidc.metadata.' . hash('sha256', TestOidcProvider::ISSUER));
        $approved = $this->idp->approve($guest->get("/auth/oidc/{$id}")->location(), 'mira-at-idp');
        $guest->follow($guest->get(str_replace('&iss=' . rawurlencode(TestOidcProvider::ISSUER), '', $approved)))->assertSee('Signing in with Example ID did not work');
        $guest->get($this->idp->approve($guest->get("/auth/oidc/{$id}")->location(), 'mira-at-idp'))->assertRedirect('/');
        $guest = $this->newClient();

        // A provider that is down when the sign-in starts.
        $this->cache->delete('oidc.metadata.' . hash('sha256', TestOidcProvider::ISSUER));
        $this->idp->outage = 500;
        $guest->follow($guest->get("/auth/oidc/{$id}"))->assertSee('Signing in with Example ID is not possible right now');
    }

    public function testSwitchedOffProvidersAreNotOffered(): void
    {
        $id = $this->addProvider(['is_enabled' => false]);
        $this->newClient()->get('/login')->assertOk()->assertDontSee('Sign in with Example ID');
        $this->newClient()->get("/auth/oidc/{$id}")->assertStatus(404);

        $this->providers()->update($this->providers()->find($id) ?? self::fail(), [...$this->values(), 'is_enabled' => true], null);
        $this->newClient()->get('/login')->assertOk()->assertSee('Sign in with Example ID');
    }

    public function testTheLastWayToSignInCannotBeDisconnected(): void
    {
        $id = $this->addProvider();
        $guest = $this->signedUpThroughProvider($id, 'Nova');
        $guest->post("/account/security/providers/{$id}/disconnect", [], ['Referer' => 'http://localhost/account/security'])->assertRedirect('/account/security');
        $guest->get('/account/security')->assertSee('This is your last way to sign in');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_identities'));

        // With a password set through the e-mailed link, it can go.
        $guest->post('/account/security/password-link')->assertRedirect('/account/security');
        preg_match('~/password/reset/([A-Za-z0-9_-]{43})~', (string) $this->mail->last()?->html, $m);
        self::assertNotEmpty($m);
        $guest->post('/password/reset/' . $m[1], ['password' => 'Fresh-passphrase-42', 'password_confirmation' => 'Fresh-passphrase-42'])->assertRedirect('/');
        $guest->post("/account/security/providers/{$id}/disconnect")->assertRedirect('/account/security');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_identities'));
        $this->newClient()->login('Nova', 'Fresh-passphrase-42')->assertRedirect('/');
    }

    public function testMembersWithoutAPasswordConfirmWithALinkByEmail(): void
    {
        $id = $this->addProvider();
        $guest = $this->signedUpThroughProvider($id, 'Nova');
        // Signing up through the provider just now counts as confirming.
        $guest->get('/account/security')->assertOk();

        $this->clock->advance(Duration::fromMinutes(16));
        $guest->get('/account/security')->assertRedirect('/confirm?return=%2Faccount%2Fsecurity');
        $page = $guest->get('/confirm?return=%2Faccount%2Fsecurity')->assertOk();
        $page->assertSee('Send me a link by e-mail')->assertDontSee('name="password"');
        $guest->post('/confirm/email', ['return' => '/account/security'])->assertRedirect('/confirm?return=%2Faccount%2Fsecurity&sent=1');
        preg_match('~/confirm/email/([A-Za-z0-9_-]{43})~', (string) $this->mail->last()?->html, $m);
        self::assertNotEmpty($m);

        $guest->get('/confirm/email/' . $m[1])->assertRedirect('/account/security');
        $guest->get('/account/security')->assertOk();
        // And only once.
        $this->clock->advance(Duration::fromMinutes(16));
        $guest->get('/confirm/email/' . $m[1])->assertRedirect('/confirm');

        // Signing in with a password never works for an account that has none.
        $this->newClient()->login('Nova', 'Any-password-1')->assertRedirect('/login');
        self::assertSame('no_password', $this->scalar("SELECT reason FROM login_log WHERE login = 'Nova' ORDER BY id DESC"));
    }

    public function testChangingTheIssuerNeedsTheSecretAgainAndDropsConnections(): void
    {
        $id = $this->addProvider();
        $this->identities()->link($id, 'mira-at-idp', $this->createMember('Mira')->id, '');
        $admin = $this->adminClient();
        $back = ['Referer' => "http://localhost/admin/sign-in/{$id}"];

        $admin->post("/admin/sign-in/{$id}", $this->form(['client_secret' => '', 'name' => 'Renamed ID']))->assertRedirect("/admin/sign-in/{$id}");
        self::assertSame('Renamed ID', $this->scalar('SELECT name FROM auth_providers WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_identities'), 'a new name keeps the connections');

        $admin->post("/admin/sign-in/{$id}", $this->form(['client_secret' => '', 'client_id' => 'another-client']), $back)->assertRedirect("/admin/sign-in/{$id}");
        $admin->get("/admin/sign-in/{$id}")->assertSee('Enter the client secret again');
        self::assertSame(TestOidcProvider::CLIENT_ID, $this->scalar('SELECT client_id FROM auth_providers WHERE id = ?', [$id]));

        $admin->post("/admin/sign-in/{$id}", $this->form(['issuer' => 'https://other.example.test']), $back)->assertRedirect("/admin/sign-in/{$id}");
        $admin->get("/admin/sign-in/{$id}")->assertSee('No usable OpenID Connect configuration');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_identities'));

        $changes = (string) $this->scalar("SELECT changes FROM admin_log WHERE action = 'sign_in_provider_update' ORDER BY id DESC");
        self::assertStringContainsString('Renamed ID', $changes);
        self::assertSame(0, $this->secretsInLog());

        $admin->post("/admin/sign-in/{$id}/delete")->assertRedirect('/admin/sign-in');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM auth_providers'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_identities'));
        self::assertSame(['sign_in_provider_update', 'sign_in_provider_delete'], static::$db->column("SELECT action FROM admin_log WHERE target_type = 'sign_in_provider' ORDER BY id"));
    }

    public function testANewIssuerDropsTheOldConnections(): void
    {
        $id = $this->addProvider();
        $this->identities()->link($id, 'mira-at-idp', $this->createMember('Mira')->id, '');
        $this->providers()->update($this->providers()->find($id) ?? self::fail(), [...$this->values(), 'issuer' => 'https://other.example.test'], 'new-secret');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_identities'));
    }

    public function testConnectedAccountsGoWithTheAccount(): void
    {
        $id = $this->addProvider();
        $mira = $this->createMember('Mira');
        $this->identities()->link($id, 'mira-at-idp', $mira->id, 'mira@idp.example.test');
        $this->app()->container->get(AccountEraser::class)->erase($mira);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_identities'));
    }

    public function testSignUpsThroughAProviderWaitForApprovalWithTheirNote(): void
    {
        $this->app()->container->get(Settings::class)->save(['approve_registrations' => true]);
        $id = $this->addProvider();
        $guest = $this->newClient();
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->get($this->idp->approve($start->location(), 'applicant', ['email' => 'pia@example.test', 'email_verified' => true]))->assertRedirect('/auth/oidc/signup');
        $guest->get('/auth/oidc/signup')->assertOk()->assertSee('A note to the team')->assertSee('name="note"');

        $guest->post('/auth/oidc/signup', ['username' => 'Pia', 'note' => 'Coach of the youth team.'])->assertRedirect('/');
        $userId = $this->userId('Pia');
        self::assertSame('moderated', $this->scalar('SELECT state FROM users WHERE id = ?', [$userId]));
        self::assertSame('Coach of the youth team.', $this->scalar('SELECT note FROM registration_requests WHERE user_id = ?', [$userId]));
        $this->adminClient()->get('/mod/registrations')->assertOk()->assertSee('Pia')->assertSee('Signed up with Example ID')->assertSee('Coach of the youth team.');
    }

    public function testWhereOnlyTheInvitedJoinAProviderAsksForAnInvitationToo(): void
    {
        $this->app()->container->get(Settings::class)->save(['registration_mode' => 'invite', 'approve_registrations' => true]);
        $id = $this->addProvider();
        $guest = $this->newClient();
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->follow($guest->get($this->idp->approve($start->location(), 'stranger', ['email' => 'new@example.test', 'email_verified' => true])))
            ->assertSee('new members join by invitation only. If you have an invitation, open its link first.');
        $guest->get('/auth/oidc/signup')->assertRedirect('/login');

        // The link of an evening for newcomers: into a group, and past the team.
        $invitations = $this->app()->container->get(Invitations::class);
        $group = static::$db->insert('user_groups', [
            'title' => 'Newcomers', 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp(),
        ]);
        $admin = $this->app()->container->get(ActingMember::class)->visitor($this->userId('Admin')) ?? self::fail('No visitor');
        $link = $invitations->createLink($admin, 'Open evening', '', 7, 0, $group, true);
        $guest->get('/invite/' . $invitations->code($link))->assertRedirect('/register');
        $guest->get('/register')->assertOk()->assertSee('Sign up with Example ID')->assertSee('You will be in the group Newcomers.');

        $start = $guest->get("/auth/oidc/{$id}");
        $guest->get($this->idp->approve($start->location(), 'stranger', ['email' => 'new@example.test', 'email_verified' => true]))->assertRedirect('/auth/oidc/signup');
        $guest->get('/auth/oidc/signup')->assertOk()->assertSee('You are invited to Test Board')->assertSee('The team does not have to approve your account first.')->assertDontSee('name="note"');
        $guest->post('/auth/oidc/signup', ['username' => 'Nova'])->assertRedirect('/');

        $nova = $this->userId('Nova');
        self::assertSame('valid', $this->scalar('SELECT state FROM users WHERE id = ?', [$nova]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$nova, $group]));
        self::assertSame($link->id, (int) $this->scalar('SELECT invitation_id FROM invited_members WHERE user_id = ?', [$nova]));
        self::assertSame(1, (int) $this->scalar('SELECT uses FROM invitations WHERE id = ?', [$link->id]));
    }

    public function testWhatAGuestWroteIsPostedWhenTheySignUpOrInThroughAProvider(): void
    {
        $id = $this->addProvider();
        $thread = $this->startThread($this->adminClient(), 'Write first');
        $guest = $this->newClient();
        $guest->post("/threads/{$thread}/reply", ['early' => '1', 'message' => 'My first words here.', 'next' => 'register'])->assertRedirect('/register');
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->get($this->idp->approve($start->location(), 'nova', ['email' => 'nova@example.test', 'email_verified' => true]))->assertRedirect('/auth/oidc/signup');
        $guest->get('/auth/oidc/signup')->assertOk()->assertSee('My first words here.')->assertSee('as soon as you are signed in');
        $guest->post('/auth/oidc/signup', ['username' => 'Nova'])->assertRedirect('/posts/');
        self::assertSame('My first words here.', $this->scalar('SELECT message FROM posts WHERE user_id = ?', [$this->userId('Nova')]));

        // And again when they sign in the next time.
        $guest->post('/logout');
        $this->clock->advance(Duration::fromMinutes(1));
        $guest->post("/threads/{$thread}/reply", ['early' => '1', 'message' => 'Back again.', 'next' => 'login'])->assertRedirect('/login');
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->follow($guest->get($this->idp->approve($start->location(), 'nova', ['email' => 'nova@example.test', 'email_verified' => true]))->assertRedirect('/posts/'))
            ->assertSee('Your reply has been posted.')->assertSee('Back again.');
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM posts WHERE user_id = ?', [$this->userId('Nova')]));

        // Where the provider did not confirm the address, the text waits until they do.
        $this->app()->container->get(Settings::class)->save(['email_verification' => true]);
        $other = $this->newClient();
        $other->post("/threads/{$thread}/reply", ['early' => '1', 'message' => 'Not confirmed yet.', 'next' => 'register'])->assertRedirect('/register');
        $start = $other->get("/auth/oidc/{$id}");
        $other->get($this->idp->approve($start->location(), 'maybe', ['email' => 'maybe@example.test', 'email_verified' => false]))->assertRedirect('/auth/oidc/signup');
        $other->get('/auth/oidc/signup')->assertOk()->assertSee('as soon as you have confirmed your e-mail address');
        $other->post('/auth/oidc/signup', ['username' => 'Maybe', 'email' => 'maybe@example.test'])->assertRedirect("/threads/{$thread}");
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM early_posts WHERE user_id = ?', [$this->userId('Maybe')]));
    }

    public function testBlockedAddressesCannotSignUpThroughAProviderEither(): void
    {
        $id = $this->addProvider();
        $guest = $this->newClient();
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->get($this->idp->approve($start->location(), 'blocked', ['email' => 'ben@example.test', 'email_verified' => true]))->assertRedirect('/auth/oidc/signup');
        // Written directly: the test client's own address could not be blocked through the board.
        static::$db->insert('registration_blocks', ['ip' => '127.0.0.1', 'user_id' => 0, 'reason' => '', 'created_by_user_id' => 1, 'created_at' => $this->clock->timestamp(), 'expires_at' => $this->clock->timestamp() + 3600]);

        $guest->post('/auth/oidc/signup', ['username' => 'Ben'])->assertRedirect('/login');
        $guest->get('/login')->assertSee('New accounts cannot be registered from your network');
        self::assertNull($this->row("SELECT id FROM users WHERE username = 'Ben'"));
        // The pending sign-up is gone, so the form does not come back.
        $guest->get('/auth/oidc/signup')->assertRedirect('/login');
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function addProvider(array $changes = []): int
    {
        return $this->providers()->create(ProviderKind::OpenId, [...$this->values(), ...$changes], TestOidcProvider::SECRET);
    }

    /**
     * @return array{name: string, issuer: string, client_id: string, scopes: string, is_enabled: bool, allow_registration: bool, display_order: int}
     */
    private function values(): array
    {
        return [
            'name' => 'Example ID',
            'issuer' => TestOidcProvider::ISSUER,
            'client_id' => TestOidcProvider::CLIENT_ID,
            'scopes' => 'openid email profile',
            'is_enabled' => true,
            'allow_registration' => true,
            'display_order' => 0,
        ];
    }

    /**
     * @param array<string, string> $changes
     * @return array<string, string>
     */
    private function form(array $changes = []): array
    {
        return [
            'name' => 'Example ID',
            'issuer' => TestOidcProvider::ISSUER,
            'client_id' => TestOidcProvider::CLIENT_ID,
            'client_secret' => TestOidcProvider::SECRET,
            'scopes' => 'openid email profile',
            'is_enabled' => '1',
            'allow_registration' => '1',
            'display_order' => '0',
            ...$changes,
        ];
    }

    private function signedUpThroughProvider(int $id, string $name): TestClient
    {
        $guest = $this->newClient();
        $start = $guest->get("/auth/oidc/{$id}");
        $guest->get($this->idp->approve($start->location(), strtolower($name) . '-subject', ['email' => strtolower($name) . '@example.test', 'email_verified' => true]))->assertRedirect('/auth/oidc/signup');
        $guest->post('/auth/oidc/signup', ['username' => $name])->assertRedirect('/');
        return $guest;
    }

    private function authorizationUrl(string $page): string
    {
        self::assertMatchesRegularExpression('~href="(https://id\.example\.test/authorize\?[^"]+)"~', $page);
        preg_match('~href="(https://id\.example\.test/authorize\?[^"]+)"~', $page, $m);
        return html_entity_decode($m[1]);
    }

    private function secretsInLog(): int
    {
        $like = '%' . TestOidcProvider::SECRET . '%';
        return (int) static::$db->scalar('SELECT COUNT(*) FROM admin_log WHERE changes LIKE ? OR details LIKE ?', [$like, $like]);
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    private function providers(): Providers
    {
        return $this->app()->container->get(Providers::class);
    }

    private function identities(): Identities
    {
        return $this->app()->container->get(Identities::class);
    }
}
