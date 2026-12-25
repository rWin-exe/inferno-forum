<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Mail\Message;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Time\Duration;

final class LocalizationTest extends ForumTestCase
{
    private const array GERMAN_BROWSER = ['Accept-Language' => 'de-DE,de;q=0.9,en;q=0.8'];
    private const array ENGLISH_BROWSER = ['Accept-Language' => 'en-GB,en;q=0.9'];

    public function testGuestsGetTheBoardDefaultLanguage(): void
    {
        $this->client->get('/')->assertOk()->assertSee('<html lang="en"')->assertSee('Log in');

        $this->saveSettings([Setting::DefaultLocale->value => 'de']);
        $this->newClient()->get('/')->assertOk()->assertSee('<html lang="de"')->assertSee('Anmelden');
    }

    public function testGuestsGetTheirBrowserLanguage(): void
    {
        $response = $this->client->get('/', self::GERMAN_BROWSER)->assertOk();

        $response->assertSee('<html lang="de"')->assertSee('Anmelden')->assertSee('Neuigkeiten')->assertDontSee('Log in');
        self::assertStringContainsString('Accept-Language', (string) $response->header('Vary'));
        // Client-side phrases (live timestamps etc.) come in the same language.
        $response->assertSee('"time.just_now":"Gerade eben"');
    }

    public function testBrowserDetectionCanBeTurnedOff(): void
    {
        $this->saveSettings([Setting::DetectBrowserLanguage->value => false]);

        $this->client->get('/', self::GERMAN_BROWSER)->assertOk()->assertSee('<html lang="en"');
    }

    public function testFooterOffersEveryInstalledLanguage(): void
    {
        $page = $this->client->get('/', self::GERMAN_BROWSER)->assertOk();

        $page->assertSee('action="/language"');
        self::assertMatchesRegularExpression('~<option value="de" lang="de"\s+selected>Deutsch</option>~', $page->body());
        self::assertMatchesRegularExpression('~<option value="en" lang="en"\s*>English</option>~', $page->body());
    }

    public function testGuestsCanSwitchLanguageForTheirVisit(): void
    {
        $response = $this->client->post('/language', ['locale' => 'de'], ['Referer' => 'http://localhost/whats-new?page=2']);
        self::assertSame('/whats-new?page=2', $response->location());

        // The choice beats the browser's preference...
        $this->client->get('/', self::ENGLISH_BROWSER)->assertSee('<html lang="de"');
        // ...and can be changed back.
        $this->client->post('/language', ['locale' => 'en']);
        $this->client->get('/', self::GERMAN_BROWSER)->assertSee('<html lang="en"');
    }

    public function testLanguageSwitchOnlyReturnsToPagesOnThisBoard(): void
    {
        $home = $this->client->post('/language', ['locale' => 'de'])->location();

        foreach (['https://evil.example/phish', 'http://localhost.evil.example/', 'http://localhost:8443/members', 'http://localhost//evil.example/', 'javascript:alert(1)'] as $referer) {
            self::assertSame($home, $this->client->post('/language', ['locale' => 'de'], ['Referer' => $referer])->location(), $referer);
        }
    }

    public function testUnknownLanguagesAndForgedRequestsAreRejected(): void
    {
        foreach (['xx', '../en', '', 'de/../../config'] as $locale) {
            $this->client->post('/language', ['locale' => $locale])->assertStatus(400);
        }
        $this->client->post('/language', ['locale' => 'de', '_token' => 'forged'])->assertStatus(419);
        $this->client->get('/')->assertSee('<html lang="en"');
    }

    public function testMembersKeepTheirLanguageOnEveryDevice(): void
    {
        $member = $this->memberClient('Lena');
        $member->post('/language', ['locale' => 'de'])->assertRedirect();
        self::assertSame('de', $this->scalar('SELECT locale FROM users WHERE username = ?', ['Lena']));

        $laptop = $this->newClient();
        $laptop->login('Lena', 'Member-pass-4-x')->assertRedirect('/');
        $laptop->get('/', self::ENGLISH_BROWSER)->assertSee('<html lang="de"');
    }

    public function testPreferencesSaveTheLanguage(): void
    {
        $member = $this->memberClient('Jonas');
        $member->get('/account/preferences')->assertOk()->assertSee('name="locale"')->assertSee('<option value="de"');

        $member->post('/account/preferences', ['theme' => 'auto', 'locale' => 'de', 'timezone' => 'Europe/Berlin'])->assertRedirect('/account/preferences');
        $member->get('/account/preferences')->assertSee('<html lang="de"')->assertSee('Deine Änderungen wurden gespeichert.');

        $member->post('/account/preferences', ['theme' => 'auto', 'locale' => 'xx', 'timezone' => 'UTC'])->assertRedirect('/account/preferences');
        self::assertSame('de', $this->scalar('SELECT locale FROM users WHERE username = ?', ['Jonas']));
    }

    public function testNewMembersKeepTheLanguageTheyRegisteredIn(): void
    {
        $this->saveSettings([Setting::EmailVerification->value => true]);
        $page = $this->client->get('/register', self::GERMAN_BROWSER)->assertOk()->assertSee('<html lang="de"');
        $this->clock->advance(Duration::fromSeconds(10));

        $this->client->post('/register', [
            ...$this->registrationFields($page),
            'username' => 'Mira',
            'email' => 'mira@example.test',
            'password' => 'A-good-passphrase-7',
            'password_confirmation' => 'A-good-passphrase-7',
            'website' => '',
        ], self::GERMAN_BROWSER)->assertRedirect('/');

        self::assertSame('de', $this->scalar('SELECT locale FROM users WHERE username = ?', ['Mira']));
        $message = $this->mail->last();
        self::assertNotNull($message);
        self::assertStringStartsWith('Bestätige deine E-Mail-Adresse', $message->subject);
        self::assertStringContainsString('<html lang="de" dir="ltr">', $message->html);
    }

    public function testErrorPagesAndJsonErrorsAreTranslated(): void
    {
        $this->client->get('/threads/999999', self::GERMAN_BROWSER)->assertStatus(404)
            ->assertSee('<title>Seite nicht gefunden')
            ->assertSee('Die gesuchte Seite existiert nicht');

        $json = $this->client->get('/threads/999999', [...self::GERMAN_BROWSER, 'Accept' => 'application/json'])->assertStatus(404);
        self::assertSame('Die angeforderte Seite wurde nicht gefunden.', $json->json()['error']);

        $threadId = $this->startThread($this->adminClient());
        $login = $this->client->post("/threads/{$threadId}/watch", [], [...self::GERMAN_BROWSER, 'Accept' => 'application/json'])->assertStatus(401);
        self::assertSame('Dafür musst du angemeldet sein.', $login->json()['error']);
    }

    public function testWatchNotificationsAreWrittenInEachRecipientsLanguage(): void
    {
        $author = $this->memberClient('Oliver');
        $threadId = $this->startThread($author, 'Release planning');

        $greta = $this->memberClient('Greta');
        $greta->post('/language', ['locale' => 'de']);
        $greta->post("/threads/{$threadId}/watch", ['email' => '1'])->assertRedirect();
        $ada = $this->memberClient('Ada');
        $ada->post("/threads/{$threadId}/watch", ['email' => '1'])->assertRedirect();

        // The reply comes from someone browsing in German; each e-mail follows its recipient.
        $author->post('/language', ['locale' => 'de']);
        $this->reply($author, $threadId, 'A new reply');

        $subjects = array_column(array_map(static fn (Message $m): array => ['to' => $m->to, 'subject' => $m->subject, 'html' => $m->html], $this->mail->messages), null, 'to');
        self::assertSame('Neue Antwort in „Release planning“', $subjects['greta@example.test']['subject'] ?? null);
        self::assertStringContainsString('<html lang="de" dir="ltr">', $subjects['greta@example.test']['html']);
        self::assertSame('New reply in “Release planning”', $subjects['ada@example.test']['subject'] ?? null);
        self::assertStringContainsString('<html lang="en" dir="ltr">', $subjects['ada@example.test']['html']);
    }

    public function testMembersWithAnUninstalledLanguageGetTheBoardDefault(): void
    {
        $author = $this->memberClient('Oliver');
        $threadId = $this->startThread($author, 'Release planning');
        $reader = $this->memberClient('Pierre');
        $reader->post("/threads/{$threadId}/watch", ['email' => '1'])->assertRedirect();
        static::$db->update('users', ['locale' => 'fr', 'locale_auto' => false], ['username' => 'Pierre']);
        $this->saveSettings([Setting::DefaultLocale->value => 'de']);

        $reader->get('/', self::ENGLISH_BROWSER)->assertSee('<html lang="de"');
        $this->reply($author, $threadId, 'A new reply');
        self::assertSame('Neue Antwort in „Release planning“', $this->mail->last()?->subject);
    }

    public function testClosedBoardMessageFollowsTheVisitorsLanguage(): void
    {
        $this->saveSettings([Setting::BoardClosed->value => true]);

        $this->client->get('/', self::GERMAN_BROWSER)->assertStatus(503)->assertSee('Wir führen gerade Wartungsarbeiten durch');
        $this->newClient()->get('/', self::ENGLISH_BROWSER)->assertStatus(503)->assertSee('We are performing maintenance');

        // A message the administrator wrote is shown as written.
        $this->saveSettings([Setting::BoardClosedMessage->value => 'Back on Monday.']);
        $this->newClient()->get('/', self::GERMAN_BROWSER)->assertStatus(503)->assertSee('Back on Monday.');
        $this->adminClient()->get('/')->assertOk();
    }

    public function testAdministratorsChooseTheDefaultLanguage(): void
    {
        $admin = $this->adminClient();
        $page = $admin->get('/admin/settings')->assertOk()->assertSee('name="default_locale"');
        self::assertMatchesRegularExpression('~<option value="de"\s*>Deutsch</option>~', $page->body());

        $admin->post('/admin/settings', ['default_locale' => 'de', 'detect_browser_language' => '1'])->assertRedirect('/admin/settings');
        self::assertSame('de', $this->setting(Setting::DefaultLocale));
        self::assertTrue($this->setting(Setting::DetectBrowserLanguage));

        $admin->post('/admin/settings', ['default_locale' => 'xx'])->assertRedirect('/admin/settings');
        self::assertSame('de', $this->setting(Setting::DefaultLocale), 'Codes that are not installed are ignored.');
        self::assertFalse($this->setting(Setting::DetectBrowserLanguage));

        // The administrator's own language does not change with the default.
        $admin->get('/admin/settings')->assertSee('<html lang="en"');
    }

    /**
     * @param array<string, string|int|bool> $values
     */
    private function saveSettings(array $values): void
    {
        $this->app()->container->get(Settings::class)->save($values);
    }

    private function setting(Setting $setting): string|int|bool
    {
        return $this->app()->container->get(Settings::class)->get($setting);
    }
}
