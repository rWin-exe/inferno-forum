<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\BoardDirectory;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Time\Duration;

/** Times and language that follow the browser, and accounts whose member chose their own. */
final class FollowBrowserTest extends ForumTestCase
{
    private const array GERMAN_BROWSER = ['Accept-Language' => 'de-DE,de;q=0.9'];
    private const array ENGLISH_BROWSER = ['Accept-Language' => 'en-GB,en;q=0.9'];
    private const array PREFERENCES = ['theme' => 'auto', 'locale' => 'en', 'timezone' => 'UTC'];

    public function testNewAccountsStartWithTheBrowsersTimeZoneAndLanguage(): void
    {
        $this->saveSettings([Setting::DefaultTimezone->value => 'Europe/Vienna']);
        $this->client->get('/register')->assertSee('<input type="hidden" name="timezone" value="" data-browser-zone>');

        $this->register($this->newClient(), 'Mira', 'Asia/Calcutta', self::GERMAN_BROWSER);
        self::assertSame(['Asia/Kolkata', 1, 'de', 1], $this->account('Mira'));

        // A browser that names no zone, or none that exists: the board's until it does.
        $this->register($this->newClient(), 'Jonas', '');
        self::assertSame(['Europe/Vienna', 1, 'en', 1], $this->account('Jonas'));
        $this->register($this->newClient(), 'Zoe', 'Mars/Olympus_Mons');
        self::assertSame(['Europe/Vienna', 1, 'en', 1], $this->account('Zoe'));

        // Who picked a language before keeps it.
        $chose = $this->newClient();
        $chose->get('/');
        $chose->post('/language', ['locale' => 'de'])->assertRedirect();
        $this->register($chose, 'Kenji', 'Asia/Tokyo', self::ENGLISH_BROWSER);
        self::assertSame(['Asia/Tokyo', 1, 'de', 0], $this->account('Kenji'));

        // On a board that does not go by the browser's language, accounts do not either.
        $this->saveSettings([Setting::DetectBrowserLanguage->value => false]);
        $this->register($this->newClient(), 'Nadia', '', self::GERMAN_BROWSER);
        self::assertSame(['Europe/Vienna', 1, 'en', 0], $this->account('Nadia'));
    }

    public function testPagesSayInWhichTimeZoneTheyAreWritten(): void
    {
        $this->clock->set((int) gmmktime(20, 30, 0, 12, 22, 2026));
        $thread = $this->startThread($this->memberClient('Lena'), 'Late in the evening');
        $this->saveSettings([Setting::DefaultTimezone->value => 'Asia/Tokyo']);

        $guest = $this->newClient();
        $page = $guest->follow($guest->get('/threads/' . $thread));
        self::assertStringContainsString('title="December 23, 2026 at 5:30', $page->body());
        self::assertSame(['Asia/Tokyo', true, null], $this->zoneOf($page));

        // Members read in their account's zone. The script only changes that where it follows the browser.
        $jonas = $this->memberClient('Jonas');
        self::assertSame(['Asia/Tokyo', true, '/account/timezone'], $this->zoneOf($jonas->get('/')));
        $jonas->post('/account/preferences', [...self::PREFERENCES, 'timezone' => 'America/New_York']);
        self::assertSame(['America/New_York', false, '/account/timezone'], $this->zoneOf($jonas->get('/')));
        self::assertStringContainsString('title="December 22, 2026 at 3:30', $jonas->follow($jonas->get('/threads/' . $thread))->body());
    }

    public function testAnAccountTakesOverItsBrowsersTimeZone(): void
    {
        $jonas = $this->memberClient('Jonas');
        self::assertSame(['UTC', 1], array_slice($this->account('Jonas'), 0, 2));
        self::assertSame(['timezone' => 'Asia/Kolkata'], $jonas->postJson('/account/timezone', ['timezone' => 'Asia/Calcutta'])->assertOk()->json());
        self::assertSame(['Asia/Kolkata', 1], array_slice($this->account('Jonas'), 0, 2));
        $jonas->postJson('/account/timezone', ['timezone' => 'Mars/Olympus_Mons'])->assertStatus(422);

        // A zone someone chose stays where it is.
        $jonas->post('/account/preferences', [...self::PREFERENCES, 'timezone' => 'Europe/Lisbon'])->assertRedirect('/account/preferences');
        self::assertSame(['timezone' => 'Europe/Lisbon'], $jonas->postJson('/account/timezone', ['timezone' => 'Asia/Tokyo'])->assertOk()->json());
        self::assertSame(['Europe/Lisbon', 0], array_slice($this->account('Jonas'), 0, 2));

        $this->newClient()->postJson('/account/timezone', ['timezone' => 'Asia/Tokyo'])->assertStatus(401);
    }

    public function testPreferencesLeaveTimeZoneAndLanguageToTheBrowser(): void
    {
        $jonas = $this->memberClient('Jonas');
        $jonas->post('/account/preferences', [...self::PREFERENCES, 'locale' => 'de', 'timezone' => 'Europe/Lisbon']);
        self::assertSame(['Europe/Lisbon', 0, 'de', 0], $this->account('Jonas'));
        $jonas->get('/account/preferences', self::ENGLISH_BROWSER)
            ->assertSee('<option value="de" lang="de" selected>')->assertSee('<option value="Europe/Lisbon" selected>')->assertSee('Dein Konto verwendet Europe/Lisbon');

        $automatic = [...self::PREFERENCES, 'locale' => 'auto', 'timezone' => 'auto'];
        $jonas->post('/account/preferences', [...$automatic, 'browser_timezone' => 'America/New_York'], self::ENGLISH_BROWSER)->assertRedirect('/account/preferences');
        self::assertSame(['America/New_York', 1, 'en', 1], $this->account('Jonas'));
        $page = $jonas->get('/account/preferences', self::ENGLISH_BROWSER)->assertSee('Your changes have been saved.');
        self::assertSame(2, substr_count($page->body(), '<option value="auto" selected>Automatic (browser)</option>'));

        // Without a script, the zone stays as it was until a browser names one.
        $jonas->post('/account/preferences', $automatic)->assertRedirect('/account/preferences');
        self::assertSame(['America/New_York', 1, 'en', 1], $this->account('Jonas'));
    }

    public function testTheLanguageFollowsTheBrowserUntilTheMemberChoosesOne(): void
    {
        $jonas = $this->memberClient('Jonas');
        self::assertSame(['en', 1], array_slice($this->account('Jonas'), 2));

        $jonas->get('/', self::GERMAN_BROWSER)->assertSee('<html lang="de"');
        self::assertSame(['de', 1], array_slice($this->account('Jonas'), 2), 'E-mails are written in the language last read.');
        // A browser that says nothing, or wants a language that is not installed, changes nothing.
        $jonas->get('/')->assertSee('<html lang="de"');
        $jonas->get('/', ['Accept-Language' => 'fi'])->assertSee('<html lang="de"');

        // A program with the member's key gets that language, and does not change it.
        $key = $this->app()->container->get(ApiKeys::class)->create('Test key', (int) $this->scalar('SELECT id FROM users WHERE username = ?', ['Jonas']), [ApiScope::Read], 0, 1)[0];
        $missing = $this->newClient()->get('/api/v1/threads/999999', ['Authorization' => 'Bearer ' . $key, ...self::ENGLISH_BROWSER])->assertStatus(404);
        self::assertSame('Die angeforderte Seite wurde nicht gefunden.', $missing->json()['error']);
        self::assertSame(['de', 1], array_slice($this->account('Jonas'), 2));

        // The switch at the foot of each page is a choice.
        $jonas->post('/language', ['locale' => 'en'], self::GERMAN_BROWSER)->assertRedirect();
        self::assertSame(['en', 0], array_slice($this->account('Jonas'), 2));
        $jonas->get('/', self::GERMAN_BROWSER)->assertSee('<html lang="en"');
    }

    public function testEmailsToPeopleWithoutAnAccountUseTheBoardsTimeZone(): void
    {
        $this->saveSettings([Setting::DefaultTimezone->value => 'Asia/Tokyo']);
        $this->app()->container->get(SendMail::class)->handle([
            'to' => 'someone@example.test', 'locale' => 'en', 'subject' => ['key' => 'emails.email_changed_subject', 'arguments' => ['board' => 'Board']],
            'template' => 'email_changed',
            'data' => [
                'name' => 'Someone', 'board_name' => 'Board', 'board_url' => BoardDirectory::url() . '/', 'new_address' => 'new@example.test',
                'at' => gmmktime(20, 30, 0, 12, 22, 2026), 'contact' => '',
            ],
        ]);
        self::assertStringContainsString('(Asia/Tokyo)', (string) $this->mail->last()?->html);
        self::assertStringContainsString('December 23, 2026 at 5:30', (string) $this->mail->last()?->html);
    }

    public function testTheFrameOnOtherWebsitesKnowsTheWordsForTimes(): void
    {
        $page = $this->newClient()->get('/embed/comments?url=' . rawurlencode('https://blog.example/post'));
        self::assertSame(1, preg_match('~<script type="application/json" id="inferno-config"[^>]*>(.*?)</script>~s', $page->body(), $config));
        $config = json_decode($config[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['locale', 'timezone', 'followsBrowser', 'phrases'], array_keys($config));
        self::assertSame(['UTC', true, 'Yesterday at {time}'], [$config['timezone'], $config['followsBrowser'], $config['phrases']['time.yesterday_at']]);
        self::assertArrayNotHasKey('emoji.search', $config['phrases']);
    }

    /**
     * @param array<string, string> $headers
     */
    private function register(TestClient $client, string $name, string $timezone, array $headers = []): void
    {
        $page = $client->get('/register', $headers)->assertOk();
        $this->clock->advance(Duration::fromSeconds(10));
        $client->post('/register', [
            ...$this->registrationFields($page),
            'username' => $name,
            'email' => strtolower($name) . '@example.test',
            'password' => 'A-good-passphrase-7',
            'password_confirmation' => 'A-good-passphrase-7',
            'timezone' => $timezone,
            'website' => '',
        ], $headers)->assertRedirect('/');
    }

    /**
     * @param array<string, string|bool> $settings
     */
    private function saveSettings(array $settings): void
    {
        $this->app()->container->get(Settings::class)->save($settings);
    }

    /**
     * @return array{string, int, string, int} time zone and language, each with whether it follows the browser
     */
    private function account(string $name): array
    {
        $row = $this->row('SELECT timezone, timezone_auto, locale, locale_auto FROM users WHERE username = ?', [$name]);
        return [(string) $row['timezone'], (int) $row['timezone_auto'], (string) $row['locale'], (int) $row['locale_auto']];
    }

    /**
     * @return array{string, bool, ?string} the zone a page is written in, whether its script may use the browser's, and where it says so
     */
    private function zoneOf(TestResponse $page): array
    {
        self::assertSame(1, preg_match('~<script type="application/json" id="inferno-config"[^>]*>(.*?)</script>~s', $page->body(), $match));
        $config = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $route = $config['routes']['timezone'];
        return [$config['timezone'], $config['followsBrowser'], $route === null ? null : (string) parse_url($route, PHP_URL_PATH)];
    }
}
