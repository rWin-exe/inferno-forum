<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Auth\SignInAlerts;
use Inferno\Mail\Message;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\DataExporter;
use Inferno\Settings\Settings;
use Inferno\System\BackgroundTasks;
use Inferno\System\RunBy;
use Inferno\Tests\Support\TestClient;
use Time\Duration;

final class SignInAlertsTest extends ForumTestCase
{
    private const string FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0';
    private const string IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';

    public function testTheFirstBrowserIsQuietAndANewOneIsReported(): void
    {
        $this->memberClient('Mira');
        self::assertSame(1, $this->browsers('Mira'));
        self::assertSame([], $this->mailsTo('mira@example.test'), 'An account’s first browser is never reported.');

        $phone = $this->signIn('Mira', self::IPHONE);
        $mails = $this->mailsTo('mira@example.test');
        self::assertCount(1, $mails);
        self::assertSame('New sign-in to your account at Test Board', $mails[0]->subject);
        self::assertStringContainsString('Safari on iPhone', $mails[0]->html);
        self::assertStringContainsString('http://localhost/account/security', $mails[0]->html);
        self::assertStringContainsString('http://localhost/password/forgot', $mails[0]->html);
        self::assertSame(2, $this->browsers('Mira'));

        // The same browser again is one the account knows: nothing to report.
        $phone->post('/logout');
        $this->signIn('Mira', self::IPHONE, $phone);
        self::assertCount(1, $this->mailsTo('mira@example.test'));
        self::assertSame(2, $this->browsers('Mira'));
    }

    public function testTheBrowserCookieIsPerAccount(): void
    {
        $this->memberClient('Mira');
        $this->memberClient('Jonas');
        $shared = $this->signIn('Mira', self::FIREFOX);
        $shared->post('/logout');
        // Jonas signs in with the browser Mira used: his account never saw it.
        $this->signIn('Jonas', self::FIREFOX, $shared);
        self::assertCount(1, $this->mailsTo('jonas@example.test'));
        // The same token is stored under a different hash for each account.
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM (SELECT token_hash FROM known_browsers GROUP BY token_hash HAVING COUNT(*) > 1) AS shared'));
    }

    public function testAlertsNeedAConfirmedAddressAndCanBeTurnedOff(): void
    {
        $mira = $this->memberClient('Mira');
        // The board does not ask for confirmation, so the address counts as verified, but nobody proved it.
        static::$db->update('users', ['email_confirmed_at' => 0], ['username' => 'Mira']);
        $this->signIn('Mira', self::FIREFOX);
        self::assertSame([], $this->mailsTo('mira@example.test'), 'An address nobody confirmed learns nothing about sign-ins.');
        $mira->get('/account/security')->assertOk()->assertSee('Your e-mail address is not confirmed, so these e-mails are not sent until it is.')
            ->assertSee('Send a confirmation link');

        static::$db->update('users', ['email_confirmed_at' => $this->clock->timestamp()], ['username' => 'Mira']);
        $mira->post('/account/security/sign-in-alerts', [])->assertRedirect('/account/security#browsers');
        self::assertFalse((bool) $this->scalar("SELECT sign_in_alerts FROM users WHERE username = 'Mira'"));
        $this->signIn('Mira', self::IPHONE);
        self::assertSame([], $this->mailsTo('mira@example.test'));

        $mira->post('/account/security/sign-in-alerts', ['sign_in_alerts' => '1']);
        $this->signIn('Mira', 'SomeBrowser/1.0');
        self::assertCount(1, $this->mailsTo('mira@example.test'));
    }

    public function testAlertsAreLimitedPerHour(): void
    {
        $this->memberClient('Mira');
        for ($i = 1; $i <= 7; $i++) {
            $this->signIn('Mira', "Browser/{$i}");
        }
        self::assertCount(5, $this->mailsTo('mira@example.test'));
        self::assertSame(8, $this->browsers('Mira'), 'Every browser is still recorded.');
        $this->clock->advance(Duration::fromMinutes(61));
        $this->signIn('Mira', 'Browser/8');
        self::assertCount(6, $this->mailsTo('mira@example.test'));
    }

    public function testABrowserThatLostItsCookieIsRecordedQuietly(): void
    {
        $mira = $this->memberClient('Mira');
        // A session, but no browser cookie, and nothing recorded either.
        unset($mira->cookies[SignInAlerts::COOKIE]);
        static::$db->execute('DELETE FROM known_browsers');
        static::$db->execute("UPDATE users SET browsers_recorded_at = 0 WHERE username = 'Mira'");

        $mira->get('/account', ['User-Agent' => self::FIREFOX])->assertOk();
        self::assertArrayHasKey(SignInAlerts::COOKIE, $mira->cookies);
        self::assertSame(1, $this->browsers('Mira'));
        $mira->get('/account', ['User-Agent' => self::FIREFOX])->assertOk();
        self::assertSame(1, $this->browsers('Mira'), 'Recorded once, not on every page.');

        $mira->post('/logout');
        $this->signIn('Mira', self::FIREFOX, $mira);
        self::assertSame([], $this->mailsTo('mira@example.test'));
        $this->signIn('Mira', self::IPHONE);
        self::assertCount(1, $this->mailsTo('mira@example.test'));
    }

    public function testChangingThePasswordMakesOtherBrowsersStrangersAgain(): void
    {
        $mira = $this->memberClient('Mira');
        $phone = $this->signIn('Mira', self::IPHONE);
        self::assertCount(1, $this->mailsTo('mira@example.test'));

        $mira->post('/account/security/password', [
            'current_password' => 'Member-pass-4-x',
            'password' => 'Another-long-passphrase-9',
            'password_confirmation' => 'Another-long-passphrase-9',
        ])->assertRedirect('/account/security');
        self::assertSame(1, $this->browsers('Mira'), 'Only the browser that changed the password stays known.');

        $this->signIn('Mira', self::IPHONE, $phone, 'Another-long-passphrase-9');
        self::assertCount(2, $this->mailsTo('mira@example.test'));
        $mira->post('/logout');
        $this->signIn('Mira', self::FIREFOX, $mira, 'Another-long-passphrase-9');
        self::assertCount(2, $this->mailsTo('mira@example.test'));
    }

    public function testAPasswordResetIsNotReportedToTheAddressThatAskedForIt(): void
    {
        $this->memberClient('Mira');
        $phone = $this->newClient();
        $phone->post('/password/forgot', ['email' => 'mira@example.test'], ['User-Agent' => self::IPHONE])->assertRedirect('/login');
        preg_match('~/password/reset/([A-Za-z0-9_-]{43})~', (string) $this->mail->last()?->html, $m);
        $phone->post('/password/reset/' . $m[1], ['password' => 'Fresh-passphrase-42', 'password_confirmation' => 'Fresh-passphrase-42'], ['User-Agent' => self::IPHONE])->assertRedirect('/');
        self::assertCount(1, $this->mailsTo('mira@example.test'), 'Only the reset link itself.');
        self::assertSame(1, $this->browsers('Mira'), 'The reset makes every other browser a stranger.');
    }

    public function testUnusedBrowsersAreForgotten(): void
    {
        $this->memberClient('Mira');
        $this->clock->advance(Duration::fromHours(24 * 300));
        $this->signIn('Mira', self::IPHONE);
        $this->clock->advance(Duration::fromHours(24 * 101));
        $this->app()->container->get(BackgroundTasks::class)->run('browsers', RunBy::Hand);
        self::assertSame(1, $this->browsers('Mira'));
        self::assertSame(self::IPHONE, $this->scalar('SELECT user_agent FROM known_browsers'));
    }

    public function testTheSecurityPageNamesBrowsersInWords(): void
    {
        $this->memberClient('Mira');
        $firefox = $this->signIn('Mira', self::FIREFOX);
        $page = $firefox->get('/account/security', ['User-Agent' => self::FIREFOX])->assertOk();
        $page->assertSee('Firefox on Windows')->assertSee('This browser')->assertSee('title="' . self::FIREFOX . '"');
        self::assertSame(1, substr_count($page->body(), 'This browser'));
    }

    public function testBrowsersAreExportedAndErasedWithTheAccount(): void
    {
        $this->memberClient('Mira');
        $this->signIn('Mira', self::FIREFOX);
        $mira = $this->user((int) $this->scalar("SELECT id FROM users WHERE username = 'Mira'"));
        $path = $this->app()->container->get(DataExporter::class)->export($mira);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $account = json_decode((string) $zip->getFromName('account.json'), true);
        $zip->close();
        unlink($path);
        self::assertIsArray($account);
        $browsers = array_column($account['browsers'] ?? [], 'browser');
        sort($browsers);
        self::assertSame(['', self::FIREFOX], $browsers); // the test client's first sign-in sends no user agent
        $this->app()->container->get(AccountEraser::class)->erase($mira);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM known_browsers'));
    }

    public function testChangingTheAddressNeedsTheNewOneConfirmedAndTellsTheOldOne(): void
    {
        $mira = $this->memberClient('Mira');
        $this->app()->container->get(Settings::class)->save(['email_verification' => true]);
        // A reset link that went to the old address before the change.
        $this->newClient()->post('/password/forgot', ['email' => 'mira@example.test']);
        preg_match('~/password/reset/([A-Za-z0-9_-]{43})~', (string) $this->mail->last()?->html, $reset);

        // Signed in a while ago: the change waits until Mira confirms it is her.
        $this->clock->advance(\Time\Duration::fromMinutes(16));
        $mira->post('/account/security/email', ['email' => 'mira@new.example'], ['Referer' => 'http://localhost/account/security'])->assertRedirect('/confirm?return=%2Faccount%2Fsecurity&resend=1');
        self::assertSame('mira@example.test', $this->scalar("SELECT email FROM users WHERE username = 'Mira'"));
        $this->confirmAgain($mira, 'Member-pass-4-x');

        $mira->post('/account/security/email', ['email' => 'mira@new.example'])->assertRedirect('/account/security');
        self::assertSame(0, (int) $this->scalar("SELECT email_verified_at FROM users WHERE username = 'Mira'"));
        $mira->get('/account/security')->assertSee('Open the link we sent there to confirm it.')->assertSee('Not confirmed');

        $old = $this->mailsTo('mira@example.test');
        self::assertCount(2, $old); // the reset link, then the notice
        self::assertSame('Your e-mail address at Test Board was changed', $old[1]->subject);
        self::assertStringContainsString('m•••@new.example', $old[1]->html);
        self::assertStringNotContainsString('mira@new.example', $old[1]->html);

        // The reset link sent to the old address stopped working.
        $this->newClient()->get('/password/reset/' . $reset[1])->assertSee('This password reset link is invalid or has expired.');

        // Until the new address is confirmed, it learns nothing about sign-ins.
        $this->signIn('Mira', self::IPHONE);
        self::assertSame([], array_filter($this->mail->messages, static fn (Message $m): bool => str_starts_with($m->subject, 'New sign-in')));

        $new = $this->mailsTo('mira@new.example');
        self::assertCount(1, $new);
        preg_match('~/account/verify-email/([A-Za-z0-9_-]{43})~', $new[0]->html, $link);
        $mira->get('/account/verify-email/' . $link[1])->assertRedirect('/');
        self::assertGreaterThan(0, (int) $this->scalar("SELECT email_verified_at FROM users WHERE username = 'Mira'"));
        self::assertSame('valid', $this->scalar("SELECT state FROM users WHERE username = 'Mira'"));
    }

    public function testALinkConfirmsOnlyTheAddressItWasSentTo(): void
    {
        $mira = $this->memberClient('Mira');
        $this->app()->container->get(Settings::class)->save(['email_verification' => true]);
        static::$db->update('users', ['email_verified_at' => 0, 'email_confirmed_at' => 0], ['username' => 'Mira']);
        $mira->post('/account/resend-verification')->assertRedirect('/account/security');
        preg_match('~/account/verify-email/([A-Za-z0-9_-]{43})~', (string) $this->mail->last()?->html, $first);

        $mira->post('/account/security/email', ['email' => 'mira@new.example', 'current_password' => 'Member-pass-4-x'])->assertRedirect('/account/security');
        self::assertCount(1, $this->mailsTo('mira@example.test'), 'An address that was never confirmed is not told about the change.');

        $mira->get('/account/verify-email/' . $first[1])->assertRedirect('/');
        self::assertSame(0, (int) $this->scalar("SELECT email_verified_at FROM users WHERE username = 'Mira'"), 'The old link does not confirm the new address.');
        self::assertSame(0, (int) $this->scalar("SELECT email_confirmed_at FROM users WHERE username = 'Mira'"));

        preg_match('~/account/verify-email/([A-Za-z0-9_-]{43})~', (string) $this->mail->last()?->html, $second);
        $mira->get('/account/verify-email/' . $second[1])->assertRedirect('/');
        self::assertGreaterThan(0, (int) $this->scalar("SELECT email_verified_at FROM users WHERE username = 'Mira'"));
        self::assertGreaterThan(0, (int) $this->scalar("SELECT email_confirmed_at FROM users WHERE username = 'Mira'"));
    }

    public function testChangingTheAddressIsRateLimited(): void
    {
        $mira = $this->memberClient('Mira');
        for ($i = 1; $i <= 10; $i++) {
            $mira->post('/account/security/email', ['email' => "mira{$i}@example.test"])->assertRedirect('/account/security');
        }
        $mira->post('/account/security/email', ['email' => 'mira11@example.test'])->assertStatus(429);
        self::assertSame('mira10@example.test', $this->scalar("SELECT email FROM users WHERE username = 'Mira'"));
    }

    private function signIn(string $name, string $agent, ?TestClient $client = null, ?string $password = null): TestClient
    {
        $client ??= $this->newClient();
        $client->post('/login', ['login' => $name, 'password' => $password ?? 'Member-pass-' . strlen($name) . '-x'], ['User-Agent' => $agent])->assertRedirect('/');
        return $client;
    }

    private function browsers(string $name): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM known_browsers b JOIN users u ON u.id = b.user_id WHERE u.username = ?', [$name]);
    }

    /**
     * @return list<Message>
     */
    private function mailsTo(string $address): array
    {
        return array_values(array_filter($this->mail->messages, static fn (Message $m): bool => $m->to === $address));
    }
}
