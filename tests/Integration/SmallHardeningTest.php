<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Security\RegistrationCheck;
use Time\Duration;

/**
 * Smaller hardening: pages with secrets are not stored, newcomers' links
 * stay out of signatures, "who's online" keeps no guest addresses, a solved
 * registration check counts once, and the sign-in log keeps nothing that
 * was typed for an account that does not exist.
 */
final class SmallHardeningTest extends ForumTestCase
{
    #[\Override]
    protected static function config(): array
    {
        return ['app' => ['trusted_proxies' => ['127.0.0.1']]];
    }

    public function testPagesWithSecretsAreNotStoredByTheBrowser(): void
    {
        $mira = $this->memberClient('Mira');
        self::assertSame('private, no-store', $mira->get('/account/two-factor')->header('Cache-Control'));
        self::assertSame('private, no-store', $mira->get('/account/security')->header('Cache-Control'));
        self::assertSame('private, no-store', $this->adminClient()->get('/admin')->header('Cache-Control'));
        self::assertSame('private, no-cache', $mira->get('/members')->header('Cache-Control'));
    }

    public function testNewcomersCannotPutLinksInTheirSignature(): void
    {
        $this->countersMayDrift = true; // sets a message count by hand
        $mira = $this->memberClient('Mira');
        $mira->post('/account', ['signature' => 'Visit [my shop](https://shop.example) today'], ['Referer' => 'http://localhost/account'])->assertRedirect('/account');
        $mira->get('/account')->assertSee('Links in your signature can be added once you have written 5 posts.');
        self::assertSame('', (string) $this->scalar("SELECT signature FROM users WHERE username = 'Mira'"));
        $mira->post('/account', ['signature' => 'Just a quiet line'])->assertRedirect('/account');
        self::assertSame('Just a quiet line', $this->scalar("SELECT signature FROM users WHERE username = 'Mira'"));

        // With a few posts written, links are fine.
        static::$db->update('users', ['message_count' => 5], ['username' => 'Mira']);
        $mira->post('/account', ['signature' => 'Visit [my site](https://mira.example)'])->assertRedirect('/account');
        self::assertStringContainsString('https://mira.example', (string) $this->scalar("SELECT signature_html FROM users WHERE username = 'Mira'"));
    }

    public function testWhosOnlineKeepsNoGuestAddressesAndLimitsNewGuests(): void
    {
        $this->newClient()->get('/', ['X-Forwarded-For' => '198.51.100.20'])->assertOk();
        $row = $this->row("SELECT visitor_key, ip FROM visitor_activity WHERE user_id = 0");
        self::assertNotNull($row);
        self::assertSame('', $row['ip']);
        self::assertNotSame('g:' . substr(hash('sha256', '198.51.100.20|InfernoTest/1.0'), 0, 40), $row['visitor_key'], 'the key is not a plain hash of the address');

        // A network that keeps changing its browser name adds at most 20 guests a minute.
        foreach (range(1, 30) as $n) {
            $this->newClient()->get('/members', ['X-Forwarded-For' => '203.0.113.5', 'User-Agent' => "Browser/{$n}"]);
        }
        self::assertLessThanOrEqual(21, (int) $this->scalar('SELECT COUNT(*) FROM visitor_activity WHERE user_id = 0'));

        // Members are still listed with their address, for the team.
        $this->memberClient('Mira')->get('/members', ['X-Forwarded-For' => '192.0.2.8']);
        self::assertSame('192.0.2.8', $this->scalar("SELECT ip FROM visitor_activity WHERE user_id = (SELECT id FROM users WHERE username = 'Mira')"));
    }

    public function testASolvedRegistrationCheckCountsOnce(): void
    {
        $check = $this->app()->container->get(RegistrationCheck::class);
        $challenge = $check->challenge();
        $solution = RegistrationCheck::solve($challenge);
        self::assertTrue($check->passes($challenge, $solution, ''));
        self::assertFalse($check->passes($challenge, $solution, ''), 'the same solved check again');
        // Once it has expired, the claim is gone too.
        $this->clock->advance(Duration::fromHours(2));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM rate_limits WHERE bucket LIKE 'registration-check:%' AND expires_at >= ?", [$this->clock->timestamp()]));
    }

    public function testTheSignInLogKeepsNothingTypedForUnknownAccounts(): void
    {
        $this->newClient()->login('my-secret-password', 'whatever')->assertRedirect('/login');
        $this->newClient()->login('Admin', 'wrong-password')->assertRedirect('/login');
        self::assertSame(['', 'Admin'], static::$db->column('SELECT login FROM login_log ORDER BY id'));
    }
}
