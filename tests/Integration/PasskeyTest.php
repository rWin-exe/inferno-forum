<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Privacy\AccountEraser;
use Inferno\Tests\Support\SoftwareAuthenticator;
use Inferno\Tests\Support\TestClient;
use Inferno\User\UserRepository;

/**
 * Passkeys: adding one, signing in with it, and every way a forged or
 * replayed response must fail.
 */
final class PasskeyTest extends ForumTestCase
{
    private const string PASSWORD_MIRA = 'Member-pass-4-x';

    public function testMembersAddAPasskeyAndSignInWithIt(): void
    {
        $mira = $this->memberClient('Mira');
        // A session open for a while cannot plant a passkey until Mira confirms it is her.
        $this->clock->advance(\Time\Duration::fromMinutes(16));
        $refused = $mira->postJson('/account/passkeys/options')->assertStatus(403)->json();
        self::assertStringStartsWith('/confirm', (string) $refused['confirm']);
        $this->confirmAgain($mira, self::PASSWORD_MIRA);

        $options = $mira->postJson('/account/passkeys/options')->assertOk()->json()['publicKey'];
        self::assertSame(['localhost', 'none', 'required', 'required'], [
            $options['rp']['id'], $options['attestation'], $options['authenticatorSelection']['residentKey'], $options['authenticatorSelection']['userVerification'],
        ]);
        self::assertSame([-7, -8, -257], array_column($options['pubKeyCredParams'], 'alg'));

        $authenticator = new SoftwareAuthenticator();
        $mira->postJson('/account/passkeys', ['name' => 'Laptop', 'credential' => $authenticator->create($options)])->assertOk();
        $row = $this->row("SELECT * FROM passkeys WHERE name = 'Laptop'") ?? [];
        self::assertSame([$this->userId('Mira'), 'internal', -7], [(int) $row['user_id'], $row['transports'], (int) $row['algorithm']]);
        self::assertSame($authenticator->userHandle, $this->scalar("SELECT passkey_handle FROM users WHERE username = 'Mira'"));
        $mira->get('/account/security')->assertOk()->assertSee('value="Laptop"');

        $guest = $this->newClient();
        $guest->get('/login')->assertOk()->assertSee('data-passkey-login');
        self::assertSame('/', $this->signIn($guest, $authenticator)->assertOk()->json()['redirect']);
        $guest->get('/account')->assertOk()->assertSee('Mira');
        self::assertSame(1, (int) $this->scalar("SELECT sign_count FROM passkeys WHERE name = 'Laptop'"));
        self::assertSame(['passkey'], static::$db->column("SELECT reason FROM login_log WHERE user_id = ? AND success = 1 AND reason LIKE 'passkey%'", [$this->userId('Mira')]));
    }

    public function testWhatAGuestWroteIsPostedWhenTheySignInWithAPasskey(): void
    {
        $authenticator = $this->miraWithPasskey();
        $thread = $this->startThread($this->memberClient('Jonas'), 'Keys or passwords?');
        $guest = $this->newClient();
        $guest->post("/threads/{$thread}/reply", ['early' => '1', 'message' => 'Keys, any day.', 'next' => 'login'])->assertRedirect('/login');
        $target = (string) $this->signIn($guest, $authenticator)->assertOk()->json()['redirect'];
        $post = $this->row('SELECT id, user_id, message FROM posts WHERE thread_id = ? AND position = 1', [$thread]);
        self::assertNotNull($post);
        self::assertSame([$this->userId('Mira'), 'Keys, any day.', '/posts/' . $post['id']], [(int) $post['user_id'], $post['message'], $target]);
        $guest->follow($guest->get($target))->assertSee('Your reply has been posted.');
    }

    public function testForgedAndReplayedSignInsAreRefused(): void
    {
        $authenticator = $this->miraWithPasskey();
        $cases = [
            'another site' => ['rpId' => 'evil.example'],
            'another origin' => ['origin' => 'https://evil.example'],
            'wrong ceremony' => ['type' => 'webauthn.create'],
            'not verified' => ['flags' => SoftwareAuthenticator::USER_PRESENT],
            'not present' => ['flags' => SoftwareAuthenticator::USER_VERIFIED],
            'bad signature' => ['tamper' => true],
            'other challenge' => ['challenge' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'],
            'other account' => ['userHandle' => 'c29tZW9uZSBlbHNl'],
        ];
        foreach ($cases as $case => $overrides) {
            $guest = $this->newClient();
            $this->signIn($guest, $authenticator, $overrides)->assertStatus(422);
            $guest->get('/account')->assertRedirect('/login');
            self::assertTrue(true, $case);
        }

        // A counter that goes backwards hints at a cloned authenticator.
        $this->signIn($this->newClient(), $authenticator)->assertOk();
        $this->signIn($this->newClient(), $authenticator, ['counter' => 1])->assertStatus(422);

        // A signed response counts once, and only with the challenge it was made for.
        $guest = $this->newClient();
        $options = $guest->postJson('/login/passkey/options')->assertOk()->json()['publicKey'];
        $assertion = $authenticator->get($options);
        $guest->postJson('/login/passkey', ['credential' => $assertion])->assertOk();
        $replay = $this->newClient();
        $replay->postJson('/login/passkey/options')->assertOk();
        $replay->postJson('/login/passkey', ['credential' => $assertion])->assertStatus(422);
        $this->newClient()->postJson('/login/passkey', ['credential' => $authenticator->get($options)])->assertStatus(422);
        self::assertGreaterThanOrEqual(10, (int) $this->scalar("SELECT COUNT(*) FROM login_log WHERE reason = 'passkey_refused'"));
    }

    public function testRegistrationIsVerifiedToo(): void
    {
        $mira = $this->memberClient('Mira');
        $options = fn (): array => $mira->postJson('/account/passkeys/options', ['current_password' => self::PASSWORD_MIRA])->assertOk()->json()['publicKey'];

        $mira->postJson('/account/passkeys', ['name' => 'Evil', 'credential' => (new SoftwareAuthenticator(origin: 'https://evil.example'))->create($options())])->assertStatus(422);
        $mira->postJson('/account/passkeys', ['name' => 'Unverified', 'credential' => (new SoftwareAuthenticator())->create($options(), ['flags' => 0x41])])->assertStatus(422);
        // Without asking for options first there is no challenge to answer.
        $authenticator = new SoftwareAuthenticator();
        $stale = $options();
        $mira->postJson('/account/passkeys', ['name' => 'First', 'credential' => $authenticator->create($stale)])->assertOk();
        $mira->postJson('/account/passkeys', ['name' => 'Again', 'credential' => $authenticator->create($stale)])->assertStatus(422);
        // The same credential cannot be registered twice.
        $mira->postJson('/account/passkeys', ['name' => 'Twice', 'credential' => $authenticator->create($options())])->assertStatus(422);
        self::assertSame(['First'], static::$db->column('SELECT name FROM passkeys'));
    }

    public function testMembersManageOnlyTheirOwnPasskeys(): void
    {
        $this->miraWithPasskey();
        $id = (int) $this->scalar('SELECT id FROM passkeys');
        $mira = $this->newClient();
        $mira->login('Mira', self::PASSWORD_MIRA)->assertRedirect('/');
        $mira->post("/account/passkeys/{$id}/rename", ['name' => 'Work laptop'])->assertRedirect('/account/security');
        self::assertSame('Work laptop', $this->scalar('SELECT name FROM passkeys WHERE id = ?', [$id]));

        $jonas = $this->memberClient('Jonas');
        $jonas->post("/account/passkeys/{$id}/delete")->assertRedirect('/account/security');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM passkeys'));
        $mira->post("/account/passkeys/{$id}/delete")->assertRedirect('/account/security');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM passkeys'));
    }

    public function testDisabledAndDeletedAccountsCannotSignIn(): void
    {
        $authenticator = $this->miraWithPasskey();
        static::$db->update('users', ['state' => 'disabled'], ['username' => 'Mira']);
        $this->signIn($this->newClient(), $authenticator)->assertStatus(422);

        static::$db->update('users', ['state' => 'valid'], ['username' => 'Mira']);
        $user = $this->app()->container->get(UserRepository::class)->find($this->userId('Mira'));
        self::assertNotNull($user);
        $this->app()->container->get(AccountEraser::class)->erase($user);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM passkeys'));
        $this->signIn($this->newClient(), $authenticator)->assertStatus(422);
    }

    private function miraWithPasskey(): SoftwareAuthenticator
    {
        $mira = $this->memberClient('Mira');
        $options = $mira->postJson('/account/passkeys/options', ['current_password' => self::PASSWORD_MIRA])->assertOk()->json()['publicKey'];
        $authenticator = new SoftwareAuthenticator();
        $mira->postJson('/account/passkeys', ['name' => 'Phone', 'credential' => $authenticator->create($options)])->assertOk();
        return $authenticator;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function signIn(TestClient $client, SoftwareAuthenticator $authenticator, array $overrides = []): \Inferno\Tests\Support\TestResponse
    {
        $options = $client->postJson('/login/passkey/options')->assertOk()->json()['publicKey'];
        return $client->postJson('/login/passkey', ['credential' => $authenticator->get($options, $overrides)]);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
