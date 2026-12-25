<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Privacy\AccountEraser;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\UserRepository;
use Time\Duration;

/**
 * Versioned terms and privacy policy, and members accepting them.
 */
final class LegalTest extends ForumTestCase
{
    public function testMembersAcceptNewVersionsThatRequireIt(): void
    {
        $mira = $this->memberClient('Mira');
        $admin = $this->adminClient();
        $admin->get('/admin/legal')->assertOk()->assertSee('Not published yet');
        $this->publish($admin, 'terms', "# Rules\n\nBe **kind**.", true);

        $this->newClient()->get('/help/terms')->assertOk()->assertSee('<strong>kind</strong>')->assertSee('Version 1');
        $this->newClient()->get('/')->assertOk()->assertSee('/help/terms')->assertDontSee('/help/privacy');
        $admin->get('/')->assertOk(); // publishing means accepting

        $mira->get('/members')->assertRedirect('/legal/accept?return=%2Fmembers');
        $mira->get('/legal/accept?return=/members')->assertOk()->assertSee('Please accept our terms')->assertSee('Be <strong>kind</strong>');
        $mira->post('/legal/accept', ['return' => '/members'], ['Referer' => 'http://localhost/legal/accept'])->assertRedirect('/legal/accept');
        $mira->post('/legal/accept', ['accept' => '1', 'return' => '/members', ...$this->shownVersions($mira)])->assertRedirect('/members');
        $mira->get('/members')->assertOk();
        self::assertSame(1, (int) $this->scalar("SELECT terms_version FROM users WHERE username = 'Mira'"));

        // A correction that does not ask again…
        $this->publish($admin, 'terms', "# Rules\n\nBe **kind**, always.", false);
        $mira->get('/members')->assertOk();
        // …and a change that does.
        $this->publish($admin, 'terms', "# Rules\n\nBe kind. No spam.", true);
        $mira->get('/')->assertRedirect('/legal/accept?return=%2F');
        $mira->get('/legal/accept')->assertSee('Our terms have changed')->assertSee('Version 3');
        $shown = $this->shownVersions($mira);
        // A version published while she reads is not accepted unseen.
        $this->publish($admin, 'terms', "# Rules\n\nBe kind. No spam. No ads.", true);
        $mira->post('/legal/accept', ['accept' => '1', ...$shown], ['Referer' => 'http://localhost/legal/accept'])->assertRedirect('/legal/accept');
        $mira->get('/legal/accept')->assertSee('A new version was published while you were reading')->assertSee('Version 4');
        $mira->post('/legal/accept', ['accept' => '1', ...$this->shownVersions($mira)]);
        self::assertSame([1, 4], array_map(intval(...), static::$db->column(
            "SELECT version FROM legal_acceptances WHERE user_id = ? AND kind = 'terms' ORDER BY version",
            [$this->userId('Mira')],
        )));
        self::assertSame(['prompt', 'prompt'], static::$db->column("SELECT source FROM legal_acceptances WHERE user_id = ? ORDER BY version", [$this->userId('Mira')]));
        self::assertSame(['legal_publish', 'legal_publish', 'legal_publish', 'legal_publish'], static::$db->column("SELECT action FROM admin_log WHERE action = 'legal_publish'"));
    }

    public function testReadingSigningOutAndLeavingStayPossible(): void
    {
        $mira = $this->memberClient('Mira');
        $this->publish($this->adminClient(), 'privacy', 'We store as little as we can.', true);

        $mira->get('/help/privacy')->assertOk()->assertSee('We store as little as we can.');
        $mira->get('/account/privacy')->assertOk()->assertSee('Delete your account');
        $mira->postJson('/threads/1/watch')->assertStatus(403);
        $mira->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Sneaky', 'message' => 'Hi'])->assertRedirect('/legal/accept');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM threads WHERE title = 'Sneaky'"));
        $mira->post('/logout')->assertRedirect('/');
        $this->newClient()->get('/')->assertOk();

        $ken = $this->memberClient('Ken');
        $ken->get('/legal/accept')->assertOk();
        $ken->post('/legal/accept', ['accept' => '1', ...$this->shownVersions($ken)])->assertRedirect('/');
        $ken->get('/admin/legal')->assertStatus(403);
    }

    public function testRegistrationAsksForAcceptance(): void
    {
        $this->publish($this->adminClient(), 'terms', 'Terms text', true);
        $this->publish($this->adminClient(), 'privacy', 'Privacy text', false);

        $form = $this->newClient()->get('/register')->assertOk()->assertSee('I accept the terms of use and the privacy policy.');
        $form->assertSee('href="/help/terms"')->assertSee('href="/help/privacy"');
        $this->register('Newbie', [])->assertRedirect('/register');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM users WHERE username = 'Newbie'"));

        $client = $this->newClient();
        $this->register('Newbie', ['accept_legal' => '1'], $client)->assertRedirect('/');
        self::assertSame(['registration', 'registration'], static::$db->column('SELECT source FROM legal_acceptances WHERE user_id = ?', [$this->userId('Newbie')]));
        self::assertSame([1, 1], array_map(intval(...), array_values($this->row("SELECT terms_version, privacy_version FROM users WHERE username = 'Newbie'") ?? [])));
        $client->get('/members')->assertOk();

        // Deleting the account removes the record of its acceptance too.
        $user = $this->app()->container->get(UserRepository::class)->find($this->userId('Newbie'));
        self::assertNotNull($user);
        $this->app()->container->get(AccountEraser::class)->erase($user);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM legal_acceptances WHERE user_id = ?', [$user->id]));
    }

    private function publish(TestClient $admin, string $kind, string $body, bool $required): void
    {
        $admin->post("/admin/legal/{$kind}", [$kind . '_body' => $body, 'require_acceptance' => $required ? '1' : ''])->assertRedirect('/admin/legal');
    }

    /**
     * @param array<string, string> $extra
     */
    private function register(string $username, array $extra, ?TestClient $client = null): TestResponse
    {
        $client ??= $this->newClient();
        $page = $client->get('/register')->assertOk();
        $this->clock->advance(Duration::fromSeconds(10));
        return $client->post('/register', [
            ...$this->registrationFields($page), ...self::versionsIn($page->body()), 'username' => $username, 'email' => strtolower($username) . '@example.test',
            'password' => 'A-good-passphrase-7', 'password_confirmation' => 'A-good-passphrase-7', 'website' => '',
            ...$extra,
        ], ['Referer' => 'http://localhost/register']);
    }

    /**
     * The versions the acceptance page shows, as its hidden fields send them.
     *
     * @return array<string, array<string, string>>
     */
    private function shownVersions(TestClient $client): array
    {
        return self::versionsIn($client->get('/legal/accept')->body());
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function versionsIn(string $html): array
    {
        preg_match_all('/name="legal_version\[(\w+)\]" value="(\d+)"/', $html, $m, PREG_SET_ORDER);
        $versions = [];
        foreach ($m as [, $kind, $version]) {
            $versions[$kind] = $version;
        }
        return $versions === [] ? [] : ['legal_version' => $versions];
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
