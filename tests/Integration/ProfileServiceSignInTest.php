<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Auth\Oidc\Identities;
use Inferno\Auth\Oidc\OidcHttp;
use Inferno\Auth\Oidc\ProviderKind;
use Inferno\Auth\Oidc\Providers;
use Inferno\Kernel\Application;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\BoardDirectory;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestProfileService;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\UserState;
use PHPUnit\Framework\Attributes\DataProvider;
use Time\Duration;

/**
 * Signing in with GitHub and Discord, against services that run in the test
 * process and answer the way the documentation of the real ones describes.
 */
final class ProfileServiceSignInTest extends ForumTestCase
{
    private const array TOKEN_ENDPOINT = ['github' => 'https://github.com/login/oauth/access_token', 'discord' => 'https://discord.com/api/oauth2/token'];
    private const array PROFILE = ['github' => 'https://api.github.com/user', 'discord' => 'https://discord.com/api/v10/users/@me'];

    private TestProfileService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new TestProfileService(ProviderKind::GitHub);
    }

    protected function prepare(Application $app): Application
    {
        $app->container->instance(OidcHttp::class, $this->service);
        return $app;
    }

    /**
     * @return array<string, array{ProviderKind}>
     */
    public static function services(): array
    {
        return ['GitHub' => [ProviderKind::GitHub], 'Discord' => [ProviderKind::Discord]];
    }

    #[DataProvider('services')]
    public function testAdministratorsSetUpAServiceWithItsClientOnly(ProviderKind $kind): void
    {
        $this->service->become($kind);
        $name = $kind->defaultName();
        $page = '/admin/sign-in/new/' . $kind->value;
        $admin = $this->adminClient();
        $admin->get('/admin/sign-in')->assertOk()->assertSee($page);
        $admin->get($page)->assertOk()->assertSee("First, at {$name}")->assertSee('http://localhost/auth/oidc/callback')
            ->assertDontSee('name="issuer"')->assertDontSee('name="scopes"');
        $admin->get('/admin/sign-in/new/myspace')->assertStatus(404);
        $admin->post('/admin/sign-in', $this->form($kind, ['kind' => 'myspace']))->assertStatus(404);

        // A client the service does not know is not saved.
        $admin->post('/admin/sign-in', $this->form($kind, ['client_secret' => 'mistyped']), ['Referer' => 'http://localhost' . $page])->assertRedirect($page);
        $admin->get($page)->assertSee("{$name} does not accept this client ID with this client secret")->assertDontSee('mistyped');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM auth_providers'));

        // The address and the scopes belong to the service, whatever the form says.
        $created = $admin->post('/admin/sign-in', $this->form($kind, ['issuer' => 'https://evil.example.test', 'scopes' => 'repo guilds.join']));
        $admin->follow($created)->assertSee("{$name} was added")->assertDontSee(TestProfileService::SECRET)->assertDontSee('name="issuer"');
        $row = $this->row('SELECT * FROM auth_providers');
        self::assertNotNull($row);
        self::assertSame(
            $kind === ProviderKind::GitHub ? ['github', 'https://github.com', 'user:email'] : ['discord', 'https://discord.com', 'identify email'],
            [$row['kind'], $row['issuer'], $row['scopes']],
        );
        self::assertStringNotContainsString(TestProfileService::SECRET, (string) $row['client_secret']);
        $edit = '/admin/sign-in/' . $row['id'];
        $admin->follow($admin->post($edit . '/check'))->assertSee("{$name} accepts the client ID and the client secret");

        // One entry per service: whoever wants to add another lands on the first.
        $admin->get($page)->assertRedirect($edit);
        $admin->follow($admin->post('/admin/sign-in', $this->form($kind)))->assertSee("There is already an entry for {$name}");
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM auth_providers'));

        // Renaming the button asks nobody; another client needs its own secret.
        $asked = count($this->service->requests);
        $admin->post($edit, $this->form($kind, ['name' => 'Our ' . $name, 'client_secret' => '']))->assertRedirect($edit);
        self::assertCount($asked, $this->service->requests);
        $admin->post($edit, $this->form($kind, ['client_id' => '99', 'client_secret' => '']), ['Referer' => 'http://localhost' . $edit])->assertRedirect($edit);
        $admin->get($edit)->assertSee('Enter the client secret again');
        self::assertSame(['Our ' . $name, TestProfileService::CLIENT_ID], [$this->scalar('SELECT name FROM auth_providers'), $this->scalar('SELECT client_id FROM auth_providers')]);

        self::assertSame(['sign_in_provider_create', 'sign_in_provider_update'], static::$db->column("SELECT action FROM admin_log WHERE target_type = 'sign_in_provider' ORDER BY id"));
        $like = '%' . TestProfileService::SECRET . '%';
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM admin_log WHERE changes LIKE ? OR details LIKE ?', [$like, $like]));
    }

    #[DataProvider('services')]
    public function testWhatElseTheServiceSaysAboutTheClientIsPassedOn(ProviderKind $kind): void
    {
        $this->service->become($kind);
        $name = $kind->defaultName();
        $admin = $this->adminClient();

        // The redirect address is missing there: saved, as it is entered at the service, not here.
        $this->service->knowsRedirect = false;
        $admin->follow($admin->post('/admin/sign-in', $this->form($kind)))->assertSee('The provider was saved.')->assertSee("{$name} knows the board, but not its redirect address");
        $edit = '/admin/sign-in/' . $this->scalar('SELECT id FROM auth_providers');
        $admin->follow($admin->post($edit . '/check'))->assertSee('not its redirect address');

        // Out of reach for now, or an answer the board does not understand: saved as well.
        $this->service->knowsRedirect = true;
        $this->service->instead[self::TOKEN_ENDPOINT[$kind->value]] = [503, 'down for maintenance'];
        $admin->follow($admin->post($edit, $this->form($kind)))->assertSee("could not ask {$name}")->assertSee('HTTP 503');
        $this->service->instead[self::TOKEN_ENDPOINT[$kind->value]] = [200, '{"error":"slow_down"}'];
        $admin->follow($admin->post($edit . '/check'))->assertSee('slow_down (HTTP 200)');
    }

    #[DataProvider('services')]
    public function testMembersAreRecognisedByTheNumberOfTheirAccount(ProviderKind $kind): void
    {
        $this->service->become($kind);
        $name = $kind->defaultName();
        $number = (string) $this->service->profile['id'];
        $id = $this->addService($kind, ['allow_registration' => false]);
        $mira = $this->memberClient('Mira');
        $page = $mira->post("/account/security/providers/{$id}/connect")->assertOk()->body();
        self::assertSame(1, preg_match('~href="(https://[^"]+/authorize\?[^"]+)"~', $page, $m));
        $mira->follow($mira->get($this->service->approve(html_entity_decode($m[1]))))->assertSee("{$name} is now connected");
        self::assertSame($number, $this->scalar('SELECT subject FROM user_identities WHERE user_id = ?', [$this->userId('Mira')]));

        // She renames herself there and signs in here.
        $nameField = $kind === ProviderKind::GitHub ? 'login' : 'username';
        $former = $this->service->profile[$nameField];
        $this->service->profile[$nameField] = 'someone-new';
        $guest = $this->newClient();
        $guest->get('/login')->assertSee("Sign in with {$name}");
        $guest->get($this->service->approve($guest->get("/auth/oidc/{$id}")->location()))->assertRedirect('/');
        $guest->get('/account/security')->assertOk()->assertSee('Mira');

        // Whoever takes over her former name there is someone else here.
        $this->service->profile = [...$this->service->profile, $nameField => $former, 'id' => $kind === ProviderKind::GitHub ? 777 : '777'];
        $other = $this->newClient();
        $other->follow($other->get($this->service->approve($other->get("/auth/oidc/{$id}")->location())))->assertSee("No account here is connected to that {$name} account");
        $other->get('/account/security')->assertRedirect('/login');

        // The requests looked the way the service asks for them.
        [$exchange] = array_values(array_filter($this->service->requests, static fn (array $r): bool => $r[0] === 'POST'));
        self::assertSame(BoardDirectory::url() . '/auth/oidc/callback', $exchange[2]['redirect_uri']);
        [$lookup] = array_values(array_filter($this->service->requests, static fn (array $r): bool => $r[0] === 'GET'));
        self::assertSame(self::PROFILE[$kind->value], $lookup[1]);
        self::assertSame('Bearer ' . $this->service->tokens[0], $lookup[3]['Authorization']);
        if ($kind === ProviderKind::GitHub) {
            self::assertSame([TestProfileService::CLIENT_ID, TestProfileService::SECRET], [$exchange[2]['client_id'], $exchange[2]['client_secret']]);
            self::assertSame(['application/vnd.github+json', '2026-03-10'], [$lookup[3]['Accept'], $lookup[3]['X-GitHub-Api-Version']]);
        } else {
            self::assertStringStartsWith('Basic ', $exchange[3]['Authorization']);
            self::assertArrayNotHasKey('client_secret', $exchange[2]);
            foreach ([$exchange, $lookup] as $request) {
                // Discord wants to know which site asks: the board, not who made its software.
                self::assertMatchesRegularExpression('~^DiscordBot \(http://localhost' . BoardDirectory::path() . '/, [0-9.]+\)$~', $request[3]['User-Agent']);
            }
        }

        // The tokens were for this one question and are kept nowhere.
        self::assertCount(3, $this->service->tokens);
        foreach ($this->service->tokens as $token) {
            self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM sessions WHERE data LIKE ?', ["%{$token}%"]));
            self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_identities WHERE subject LIKE ? OR email LIKE ?', ["%{$token}%", "%{$token}%"]));
        }
    }

    public function testSigningUpWithGitHubTakesTheConfirmedAddressAndTheirName(): void
    {
        $id = $this->addService(ProviderKind::GitHub);
        $guest = $this->newClient();
        $guest->follow($this->signIn($guest, $id))->assertSee('mira@example.test')->assertSee('GitHub confirmed this address')->assertSee('value="octo-mira"');
        $guest->post('/auth/oidc/signup', ['username' => 'octo-mira', 'email' => 'ignored@example.test'])->assertRedirect('/');
        $user = $this->row('SELECT * FROM users WHERE username = ?', ['octo-mira']);
        self::assertNotNull($user);
        self::assertSame(['mira@example.test', UserState::Valid->value], [$user['email'], $user['state']]);

        // The name is taken: the next one GitHub gives, without what names here cannot have.
        $this->service->profile = ['id' => 42, 'login' => 'octo-mira', 'name' => 'Mira K. 🐙'];
        $this->service->emails = [['email' => 'other@example.test', 'primary' => true, 'verified' => true]];
        $second = $this->newClient();
        $second->follow($this->signIn($second, $id))->assertSee('value="Mira K"');
    }

    public function testTheBestAddressGitHubVouchesForIsTaken(): void
    {
        $id = $this->addService(ProviderKind::GitHub);
        $standIn = ['email' => '5839201+octo-mira@users.noreply.github.com', 'primary' => true, 'verified' => true];
        foreach ([
            // The main address is not confirmed, another one is.
            [[['email' => 'new@example.test', 'primary' => true, 'verified' => false], ['email' => 'old@example.test', 'primary' => false, 'verified' => true]], 'old@example.test', true],
            // Of several confirmed ones, the main address.
            [[['email' => 'old@example.test', 'primary' => false, 'verified' => true], ['email' => 'main@example.test', 'primary' => true, 'verified' => true]], 'main@example.test', true],
            // GitHub's stand-in for a private address reaches nobody.
            [[$standIn, ['email' => 'real@example.test', 'primary' => false, 'verified' => true]], 'real@example.test', true],
            [[$standIn], '', false],
            // Nothing confirmed: offered, but it has to be confirmed here.
            [[['email' => 'new@example.test', 'primary' => true, 'verified' => false]], 'new@example.test', false],
            [[['email' => 'not an address', 'primary' => true, 'verified' => true], 'nonsense', ['primary' => true]], '', false],
            [[], '', false],
        ] as [$emails, $address, $confirmed]) {
            $this->service->emails = $emails;
            $guest = $this->newClient();
            $page = $guest->follow($this->signIn($guest, $id))->assertOk();
            if ($confirmed) {
                $page->assertSee($address)->assertSee('GitHub confirmed this address')->assertDontSee('name="email"');
            } else {
                $page->assertSee('name="email" type="email" autocomplete="email" required value="' . $address . '"');
            }
            $this->clock->advance(Duration::fromMinutes(11)); // the limit on sign-ins started from one network
        }
    }

    public function testSignInsWorkWithoutAnAddress(): void
    {
        $this->app()->container->get(Settings::class)->save(['email_verification' => true]);
        $id = $this->addService(ProviderKind::GitHub);
        $this->service->instead['https://api.github.com/user/emails?per_page=100'] = [403, '{"message":"Resource not accessible"}'];
        $guest = $this->newClient();
        $guest->follow($this->signIn($guest, $id))->assertSee('name="email" type="email" autocomplete="email" required value=""');
        $guest->post('/auth/oidc/signup', ['username' => 'Mira', 'email' => 'mira@example.test'])->assertRedirect('/');
        self::assertSame(UserState::EmailPending->value, $this->scalar("SELECT state FROM users WHERE username = 'Mira'"), 'an address GitHub did not vouch for is confirmed here');
        self::assertStringContainsString('Confirm', (string) $this->mail->last()?->subject);

        $again = $this->newClient();
        $this->signIn($again, $id)->assertRedirect('/');
        self::assertSame('mira@example.test', $this->scalar('SELECT email FROM users WHERE username = ?', ['Mira']));
    }

    public function testSigningUpWithDiscord(): void
    {
        $this->app()->container->get(Settings::class)->save(['email_verification' => true]);
        $this->service->become(ProviderKind::Discord);
        $id = $this->addService(ProviderKind::Discord);

        // Decorations people put around their name there are left out here.
        $this->service->profile = [...$this->service->profile, 'global_name' => '✨ Luna ✨', 'username' => '_luna_'];
        $guest = $this->newClient();
        $guest->follow($this->signIn($guest, $id))->assertSee('mira@example.test')->assertSee('Discord confirmed this address')->assertSee('value="Luna"');
        $guest->post('/auth/oidc/signup', ['username' => 'Luna'])->assertRedirect('/');
        self::assertSame(UserState::Valid->value, $this->scalar("SELECT state FROM users WHERE username = 'Luna'"));

        // An address they never confirmed at Discord could be anyone's.
        $this->service->profile = ['id' => '99', 'username' => 'nova.sol', 'global_name' => null, 'email' => 'nova@example.test', 'verified' => false];
        $nova = $this->newClient();
        $nova->follow($this->signIn($nova, $id))->assertSee('value="nova.sol"')->assertSee('name="email" type="email" autocomplete="email" required value="nova@example.test"');
        $nova->post('/auth/oidc/signup', ['username' => 'nova.sol', 'email' => 'nova@example.test'])->assertRedirect('/');
        self::assertSame(UserState::EmailPending->value, $this->scalar("SELECT state FROM users WHERE username = 'nova.sol'"));

        // Accounts at Discord need no address at all.
        $this->service->profile = ['id' => '100', 'username' => 'quiet_one', 'global_name' => null, 'email' => null];
        $quiet = $this->newClient();
        $quiet->follow($this->signIn($quiet, $id))->assertSee('required value=""');
    }

    #[DataProvider('services')]
    public function testAnswersThatDoNotAddUpAreRefused(ProviderKind $kind): void
    {
        $this->service->become($kind);
        $name = $kind->defaultName();
        $id = $this->addService($kind);
        $this->identities()->link($id, (string) $this->service->profile['id'], $this->createMember('Mira')->id, '');
        $guest = $this->newClient();
        $failed = function (array $changes = []) use ($guest, $id, $name): void {
            $guest->follow($guest->get($this->service->approve($guest->get("/auth/oidc/{$id}")->location(), $changes)))->assertSee("Signing in with {$name} did not work");
            $guest->get('/account/security')->assertRedirect('/login');
            $this->clock->advance(Duration::fromMinutes(2));
        };

        $guest->follow($guest->get($this->service->deny($guest->get("/auth/oidc/{$id}")->location())))->assertSee("Signing in with {$name} was cancelled");
        $failed(['code' => 'made-up']);
        $failed(['code' => null]);
        $failed(['iss' => 'https://id.example.test']);
        if ($kind === ProviderKind::Discord) {
            $failed(['iss' => null]); // Discord always names itself
        }
        foreach ([[401, '{"message":"no"}'], [500, 'oops'], [200, 'not json'], [200, '{}'], [200, '{"id":null}'], [200, '{"id":0}'], [200, '{"id":"0"}'], [200, '{"id":"abc"}'], [200, '{"id":-5}'], [200, '{"id":[1]}']] as $answer) {
            $this->service->instead[self::PROFILE[$kind->value]] = $answer;
            $failed();
        }
        $this->service->instead = [self::TOKEN_ENDPOINT[$kind->value] => [200, '{"token_type":"bearer"}']];
        $failed();
        $this->service->instead = [self::TOKEN_ENDPOINT[$kind->value] => [200, '{"access_token":"a\\r\\nX-Injected: 1"}']];
        $failed();
        $this->service->instead = [];

        // And when everything adds up, she is in.
        $this->signIn($guest, $id)->assertRedirect('/');
        $guest->get('/account/security')->assertOk();
    }

    #[DataProvider('services')]
    public function testAnEntryFromAnImportWorksOnceItIsSetUp(ProviderKind $kind): void
    {
        $this->service->become($kind);
        $name = $kind->defaultName();
        $id = $this->providers()->forImport($kind);
        self::assertSame($id, $this->providers()->forImport($kind), 'made once');
        $this->identities()->link($id, (string) $this->service->profile['id'], $this->createMember('Mira')->id, '');
        $this->newClient()->get('/login')->assertDontSee("Sign in with {$name}");
        $this->newClient()->get("/auth/oidc/{$id}")->assertStatus(404);

        $admin = $this->adminClient();
        $admin->get('/admin/sign-in')->assertSee('Not set up yet');
        $edit = '/admin/sign-in/' . $id;
        $admin->get('/admin/sign-in/new/' . $kind->value)->assertRedirect($edit);
        $admin->get($edit)->assertSee('This provider came with an import')->assertSee("First, at {$name}")->assertSee('1 member has connected this provider')->assertDontSee('Check connection');
        $admin->post($edit, $this->form($kind, ['client_secret' => '']), ['Referer' => 'http://localhost' . $edit])->assertRedirect($edit);
        self::assertSame('', $this->scalar('SELECT client_id FROM auth_providers'));
        $admin->follow($admin->post($edit, $this->form($kind)))->assertSee('The provider was saved')->assertSee('Check connection');

        $guest = $this->newClient();
        $this->signIn($guest, $id)->assertRedirect('/');
        $guest->get('/account/security')->assertOk()->assertSee('Mira');
    }

    private function signIn(TestClient $client, int $providerId): TestResponse
    {
        return $client->get($this->service->approve($client->get("/auth/oidc/{$providerId}")->location()));
    }

    /**
     * @param array<string, bool> $changes
     */
    private function addService(ProviderKind $kind, array $changes = []): int
    {
        return $this->providers()->create($kind, [
            'name' => $kind->defaultName(),
            'issuer' => (string) $kind->metadata()?->issuer,
            'client_id' => TestProfileService::CLIENT_ID,
            'scopes' => $kind->scopes(),
            'is_enabled' => true,
            'allow_registration' => true,
            'display_order' => 0,
            ...$changes,
        ], TestProfileService::SECRET);
    }

    /**
     * @param array<string, string> $changes
     * @return array<string, string>
     */
    private function form(ProviderKind $kind, array $changes = []): array
    {
        return [
            'kind' => $kind->value,
            'name' => $kind->defaultName(),
            'client_id' => TestProfileService::CLIENT_ID,
            'client_secret' => TestProfileService::SECRET,
            'is_enabled' => '1',
            'allow_registration' => '1',
            'display_order' => '0',
            ...$changes,
        ];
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
