<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Security\RateLimiter;
use Time\Duration;

/**
 * Throttling of sign-in and confirmations: attempts are counted before
 * they are checked, successes give their slot back, nobody can lock the
 * owner out from other networks, and the "forgot password" answer does not
 * wait for the mail.
 */
final class SignInThrottleTest extends ForumTestCase
{
    #[\Override]
    protected static function config(): array
    {
        return ['app' => ['trusted_proxies' => ['127.0.0.1']]];
    }

    public function testSlotsAreTakenBeforeTheAttemptAndGivenBack(): void
    {
        $limiter = $this->app()->container->get(RateLimiter::class);
        $window = Duration::fromMinutes(10);
        foreach (range(1, 3) as $attempt) {
            self::assertNull($limiter->consume('test:bucket', 3, $window), "attempt {$attempt}");
        }
        self::assertNotNull($limiter->consume('test:bucket', 3, $window), 'the fourth has no slot');
        self::assertSame(3, (int) $this->scalar("SELECT hits FROM rate_limits WHERE bucket = 'test:bucket'"), 'a refused attempt takes nothing');

        $limiter->refund('test:bucket');
        self::assertNull($limiter->consume('test:bucket', 3, $window), 'a slot given back can be used again');

        $this->clock->advance(Duration::fromMinutes(11));
        self::assertNull($limiter->consume('test:bucket', 3, $window), 'a new window starts');
        self::assertSame(1, (int) $this->scalar("SELECT hits FROM rate_limits WHERE bucket = 'test:bucket'"));
    }

    public function testNobodyCanLockTheOwnerOutFromElsewhere(): void
    {
        $this->createMember('Mira', 'Quiet-harbor-lamp-42');
        // Mira's own browser, used before.
        $own = $this->newClient();
        $own->post('/login', ['login' => 'Mira', 'password' => 'Quiet-harbor-lamp-42'], $this->from('198.51.100.7'))->assertRedirect('/');
        $own->post('/logout', [], $this->from('198.51.100.7'));

        // Someone guesses from many networks, six times each (the limit per network).
        foreach (range(1, 9) as $n) {
            $guesser = $this->newClient();
            foreach (range(1, 6) as $guess) {
                $guesser->post('/login', ['login' => 'Mira', 'password' => "guess-{$n}-{$guess}"], $this->from("203.0.113.{$n}"))->assertRedirect('/login');
            }
            // Each network is held back once it used its share.
            $guesser->post('/login', ['login' => 'Mira', 'password' => 'Quiet-harbor-lamp-42'], $this->from("203.0.113.{$n}"))->assertRedirect('/login');
        }

        // 54 wrong guesses later, a browser Mira never used is held back…
        $stranger = $this->newClient();
        $stranger->post('/login', ['login' => 'Mira', 'password' => 'Quiet-harbor-lamp-42'], $this->from('192.0.2.50'))->assertRedirect('/login');
        $stranger->get('/login', $this->from('192.0.2.50'))->assertSee('Too many attempts');
        // …but her own browser signs in, from wherever she is.
        $own->post('/login', ['login' => 'Mira', 'password' => 'Quiet-harbor-lamp-42'], $this->from('192.0.2.51'))->assertRedirect('/');
        $own->get('/account', $this->from('192.0.2.51'))->assertOk();
    }

    public function testAnIpv6NetworkCountsAsOneAddress(): void
    {
        $this->createMember('Mira', 'Quiet-harbor-lamp-42');
        foreach (range(1, 6) as $n) {
            $this->newClient()->post('/login', ['login' => 'Mira', 'password' => "guess-{$n}"], $this->from("2001:db8:1:2::{$n}"))->assertRedirect('/login');
        }
        $client = $this->newClient();
        $client->post('/login', ['login' => 'Mira', 'password' => 'Quiet-harbor-lamp-42'], $this->from('2001:db8:1:2::99'))->assertRedirect('/login');
        // Another /64 is another network.
        $this->newClient()->post('/login', ['login' => 'Mira', 'password' => 'Quiet-harbor-lamp-42'], $this->from('2001:db8:1:3::1'))->assertRedirect('/');
    }

    public function testConfirmingThePasswordRightDoesNotCount(): void
    {
        $mira = $this->memberClient('Mira');
        // Changing the address asks for the password each time; right answers are not held against her.
        foreach (range(1, 8) as $n) {
            $mira->post('/account/security/email', ['email' => "mira{$n}@example.test", 'current_password' => 'Member-pass-4-x'])->assertRedirect('/account/security');
            $this->clock->advance(Duration::fromMinutes(8));
        }
        self::assertSame(0, (int) $this->scalar("SELECT COALESCE(SUM(hits), 0) FROM rate_limits WHERE bucket LIKE 'password-confirm:%'"));
    }

    public function testTheResetMailGoesOutAfterTheAnswerInTheMembersLanguage(): void
    {
        $this->createMember('Mira');
        static::$db->update('users', ['locale' => 'de'], ['username' => 'Mira']);
        $this->newClient()->post('/password/forgot', ['email' => 'Mira@Example.test'])->assertRedirect('/login');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM jobs WHERE failed_at > 0'));
        $mail = $this->mail->last();
        self::assertNotNull($mail);
        self::assertSame('Setze dein Passwort für Test Board zurück', $mail->subject);

        // Per network: a /64 is one address, and the address counts in any spelling.
        foreach (range(1, 4) as $n) {
            $this->newClient()->post('/password/forgot', ['email' => "someone{$n}@example.test"], $this->from("2001:db8::{$n}"))->assertRedirect('/login');
        }
        $client = $this->newClient();
        $client->post('/password/forgot', ['email' => 'someone9@example.test'], $this->from('2001:db8::77'))->assertRedirect('/login');
        $client->post('/password/forgot', ['email' => 'someone10@example.test'], $this->from('2001:db8::78'))->assertStatus(429);
    }

    /**
     * @return array<string, string>
     */
    private function from(string $ip): array
    {
        return ['X-Forwarded-For' => $ip];
    }
}
