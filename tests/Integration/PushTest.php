<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Alert\AlertService;
use Inferno\Alert\AlertType;
use Inferno\Push\Base64Url;
use Inferno\Push\P256;
use Inferno\Push\PushKeys;
use Inferno\Queue\JobRunner;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\PushReceiver;
use Inferno\Tests\Support\TestClient;
use Inferno\User\UserSummary;
use Time\Duration;

/**
 * Web push and the installable app: subscribing browsers, encrypted and
 * signed delivery of alerts and private messages, handling of push service
 * answers, and the manifest, service worker and offline page.
 */
final class PushTest extends ForumTestCase
{
    public function testMembersTurnPushOnAndOffPerBrowser(): void
    {
        $mira = $this->memberClient('Mira');
        $page = $mira->get('/account/preferences')->assertOk()->assertSee('id="push"')->assertSee('data-key="' . $this->keys()->applicationServerKey() . '"');
        $page->assertSee('Turning push notifications on needs JavaScript.');

        $browser = new PushReceiver();
        $mira->postJson('/account/push', ['subscription' => $browser->subscription()], [])->assertOk();
        $this->subscribe($mira, $browser, 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM push_subscriptions'), 'Subscribing again replaces the entry.');
        $mira->get('/account/preferences')->assertSee('Firefox · Linux')->assertSee('Browsers with push notifications');

        // Another member subscribing from the same browser takes it over.
        $jonas = $this->memberClient('Jonas');
        $this->subscribe($jonas, $browser);
        self::assertSame([$this->userId('Jonas')], array_map(intval(...), static::$db->column('SELECT user_id FROM push_subscriptions')));

        // Removing works by endpoint (this browser, from JavaScript) or from the list (a form).
        $mira->postJson('/account/push/remove', ['endpoint' => $browser->endpoint])->assertOk();
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM push_subscriptions'), 'Members only remove their own.');
        $id = (int) $this->scalar('SELECT id FROM push_subscriptions');
        $jonas->post('/account/push/remove', ['id' => (string) $id])->assertRedirect('/account/preferences#push');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM push_subscriptions'));
    }

    public function testOnlyRealPushServicesAndValidKeysAreAccepted(): void
    {
        $mira = $this->memberClient('Mira');
        foreach (['http://fcm.googleapis.com/fcm/send/x', 'https://169.254.169.254/latest/meta-data', 'https://evil.example/push'] as $endpoint) {
            $mira->postJson('/account/push', ['subscription' => new PushReceiver($endpoint)->subscription()])->assertStatus(422);
        }
        $broken = new PushReceiver()->subscription();
        $broken['keys']['p256dh'] = Base64Url::encode("\x04" . str_repeat("\x07", 64));
        $mira->postJson('/account/push', ['subscription' => $broken])->assertStatus(422);
        $broken['keys'] = ['p256dh' => new PushReceiver()->subscription()['keys']['p256dh'], 'auth' => 'c2hvcnQ'];
        $mira->postJson('/account/push', ['subscription' => $broken])->assertStatus(422);
        $this->newClient()->postJson('/account/push', ['subscription' => new PushReceiver()->subscription()])->assertStatus(401);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM push_subscriptions'));

        // A member keeps at most ten browsers: the oldest go.
        for ($i = 1; $i <= 12; $i++) {
            $this->subscribe($mira, new PushReceiver("https://fcm.googleapis.com/fcm/send/device-{$i}"));
            $this->clock->advance(Duration::fromSeconds(1));
        }
        self::assertSame(10, (int) $this->scalar('SELECT COUNT(*) FROM push_subscriptions'));
        self::assertNull($this->row("SELECT id FROM push_subscriptions WHERE endpoint = 'https://fcm.googleapis.com/fcm/send/device-2'"));
    }

    public function testAlertsArriveEncryptedSignedAndInTheMembersLanguage(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        static::$db->update('users', ['locale' => 'de'], ['username' => 'Mira']);
        $browser = new PushReceiver();
        $this->subscribe($mira, $browser);
        $thread = $this->startThread($mira, 'Fibers in practice');

        $sentAt = $this->clock->timestamp();
        $this->reply($jonas, $thread, 'A reply for Mira');
        self::assertCount(1, $this->push->requests, 'Sent right after the response, like e-mail.');
        $request = $this->push->requests[0];
        self::assertSame($browser->endpoint, $request['url']);
        self::assertSame('aes128gcm', $request['headers']['Content-Encoding']);
        self::assertSame('86400', $request['headers']['TTL']);

        $message = json_decode($browser->decrypt($request['body']), true);
        $alertId = (int) $this->scalar("SELECT id FROM alerts WHERE alert_type = 'reply'");
        self::assertSame('Test Board', $message['title']);
        self::assertSame('Jonas hat im Thema „Fibers in practice“ geantwortet.', $message['body']);
        self::assertSame("http://localhost/alerts/{$alertId}/go", $message['url']);
        self::assertStringStartsWith('http://localhost/assets/img/app-icon-192.png', $message['icon']);

        $this->assertValidVapid($request['headers']['Authorization'], 'https://fcm.googleapis.com', $sentAt + 12 * 3600);
        self::assertGreaterThan(0, (int) $this->scalar('SELECT last_sent_at FROM push_subscriptions'));
    }

    public function testGoneSubscriptionsAreRemovedAndBusyServicesTriedAgain(): void
    {
        $mira = $this->memberClient('Mira');
        $this->subscribe($mira, new PushReceiver());
        $runner = $this->app()->container->get(JobRunner::class);

        $this->push->answer(503);
        $this->alertMira(AlertType::Mention, 1);
        $runner->run(10, 5.0);
        self::assertSame(['1'], array_map(strval(...), static::$db->column('SELECT attempts FROM jobs')), 'Kept for another try.');
        $this->clock->advance(Duration::fromSeconds(61));
        $runner->run(10, 5.0);
        self::assertCount(2, $this->push->requests);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM jobs'));

        // A refused request is not retried; a subscription that is gone is forgotten.
        $this->push->answer(400, 410);
        $this->alertMira(AlertType::Mention, 2);
        $runner->run(10, 5.0);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM jobs'));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM push_subscriptions'));
        $this->alertMira(AlertType::Mention, 3);
        $runner->run(10, 5.0);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM push_subscriptions'));
    }

    public function testNothingIsPushedThatTheMemberSawOrTurnedOff(): void
    {
        $mira = $this->memberClient('Mira');
        $this->subscribe($mira, new PushReceiver());

        // Seen on the board before the job ran.
        $this->alertMira(AlertType::Mention, 1);
        $mira->get('/alerts')->assertOk();
        $this->app()->container->get(JobRunner::class)->run(10, 5.0);
        self::assertSame([], $this->push->requests);

        // Alert types that are off are not pushed either.
        $mira->post('/account/notifications', ['email_frequency' => 'instant', 'alerts' => ['reply']]);
        $this->alertMira(AlertType::Mention, 2);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM jobs'));

        // And nothing at all when the board turns push off.
        $this->app()->container->get(Settings::class)->save(['push_notifications' => false]);
        $this->alertMira(AlertType::Reply, 3);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM jobs'));
        $mira->get('/account/preferences')->assertOk()->assertDontSee('id="push"');
        $mira->postJson('/account/push', ['subscription' => new PushReceiver()->subscription()])->assertStatus(404);
    }

    public function testPrivateMessagesArePushedUntilTheyAreRead(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $browser = new PushReceiver();
        $this->subscribe($mira, $browser);

        $jonas->post('/conversations/add', ['recipients' => 'Mira', 'title' => 'Meetup on Friday', 'message' => 'Are you coming?'])->assertRedirect();
        self::assertCount(1, $this->push->requests);
        $message = json_decode($browser->decrypt($this->push->requests[0]['body']), true);
        self::assertSame('Jonas sent you a message in “Meetup on Friday”.', $message['body']);
        $messageId = (int) $this->scalar("SELECT id FROM conversation_messages WHERE message = 'Are you coming?'");
        self::assertSame("http://localhost/conversations/messages/{$messageId}", $message['url']);

        // Read in the meantime: no notification.
        $conversation = (int) $this->scalar('SELECT conversation_id FROM conversation_messages WHERE id = ?', [$messageId]);
        $this->pass();
        static::$db->update('conversation_participants', ['is_unread' => false], ['conversation_id' => $conversation, 'user_id' => $this->userId('Mira')]);
        $this->app()->container->get(\Inferno\Push\PushService::class)->messageSent([$this->userId('Mira')], $messageId);
        $this->app()->container->get(JobRunner::class)->run(10, 5.0);
        self::assertCount(1, $this->push->requests);
    }

    public function testBrowsersRenewTheirSubscriptionWithTheOldEndpoint(): void
    {
        $mira = $this->memberClient('Mira');
        $old = new PushReceiver('https://updates.push.services.mozilla.com/wpush/v2/old');
        $this->subscribe($mira, $old);
        $new = new PushReceiver('https://updates.push.services.mozilla.com/wpush/v2/new');

        // What the service worker sends: no session, no CSRF token.
        $this->newClient()->postJson('/push/renew', ['old_endpoint' => 'https://updates.push.services.mozilla.com/wpush/v2/unknown', 'subscription' => $new->subscription()])->assertStatus(404);
        $this->newClient()->postJson('/push/renew', ['old_endpoint' => $old->endpoint, 'subscription' => $new->subscription()])->assertOk();
        self::assertSame([[$this->userId('Mira'), $new->endpoint]], array_map(
            static fn (array $row): array => [(int) $row['user_id'], (string) $row['endpoint']],
            static::$db->select('SELECT user_id, endpoint FROM push_subscriptions'),
        ));
    }

    public function testTheBoardIsAnInstallableAppWithAnOfflinePage(): void
    {
        $this->app()->container->get(Settings::class)->save(['board_closed' => true]);
        $guest = $this->newClient();
        $manifest = $guest->get('/manifest.webmanifest')->assertOk();
        self::assertSame('application/manifest+json; charset=utf-8', $manifest->header('content-type'));
        $data = json_decode($manifest->body(), true);
        self::assertSame(['Test Board', '/', 'standalone'], [$data['name'], $data['start_url'], $data['display']]);
        self::assertContains('maskable', array_column($data['icons'], 'purpose'));
        foreach ($data['icons'] as $icon) {
            self::assertFileExists(dirname(__DIR__, 2) . '/public' . strtok((string) $icon['src'], '?'));
        }

        $worker = $guest->get('/sw.js')->assertOk();
        self::assertSame('text/javascript; charset=utf-8', $worker->header('content-type'));
        self::assertStringContainsString("const OFFLINE_URL = '/offline';", $worker->body());
        self::assertStringContainsString("const RENEW_URL = '/push/renew';", $worker->body());
        self::assertMatchesRegularExpression("/const VERSION = '[0-9a-f]{12}';/", $worker->body());
        $guest->get('/offline')->assertOk()->assertSee('You are offline')->assertSee('href=""');

        // The offline page is the same for everyone: nothing about the member, no form token.
        $this->app()->container->get(Settings::class)->save(['board_closed' => false]);
        $mira = $this->memberClient('Mira');
        $mira->get('/offline')->assertOk()->assertDontSee('Mira')->assertDontSee('csrf');
        $mira->get('/')->assertSee('<link rel="manifest" href="/manifest.webmanifest">');
    }

    public function testLeavingMembersTakeTheirBrowsersAlong(): void
    {
        $mira = $this->memberClient('Mira');
        $this->subscribe($mira, new PushReceiver(), 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36');
        $path = $this->app()->container->get(\Inferno\Privacy\DataExporter::class)->export($this->member('Mira', full: true));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true);
        self::assertSame('Chrome · Windows', json_decode((string) $zip->getFromName('push_devices.json'), true)[0]['browser']);
        $zip->close();
        unlink($path);

        $this->app()->container->get(\Inferno\Privacy\AccountEraser::class)->erase($this->member('Mira', full: true));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM push_subscriptions'));
    }

    public function testANewKeyIsMadeWhenTheStoredOneCannotBeRead(): void
    {
        $mira = $this->memberClient('Mira');
        $this->subscribe($mira, new PushReceiver());
        $before = $this->keys()->applicationServerKey();
        static::$db->update('push_keys', ['private_key' => 'not-readable-with-this-app-key'], ['id' => 1]);

        $after = $this->app()->container->get(PushKeys::class)->applicationServerKey();
        self::assertNotSame($before, $after);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM push_subscriptions'), 'Subscriptions made with the old key cannot work any more.');
    }

    private function subscribe(TestClient $client, PushReceiver $browser, string $userAgent = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'): void
    {
        $client->postJson('/account/push', ['subscription' => $browser->subscription()], [])->assertOk();
        if ($userAgent !== '') {
            // The device label comes from the User-Agent of the subscribing request.
            static::$db->update('push_subscriptions', ['device' => \Inferno\Push\PushSubscriptions::device($userAgent)], ['endpoint_hash' => hash('sha256', $browser->endpoint)]);
        }
    }

    private function assertValidVapid(string $authorization, string $audience, int $expires): void
    {
        self::assertMatchesRegularExpression('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $authorization);
        preg_match('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)$/', $authorization, $m);
        self::assertSame($this->keys()->applicationServerKey(), $m[4]);
        self::assertSame(['typ' => 'JWT', 'alg' => 'ES256'], json_decode((string) Base64Url::decode($m[1]), true));
        $claims = json_decode((string) Base64Url::decode($m[2]), true);
        self::assertSame($audience, $claims['aud']);
        self::assertSame($expires, $claims['exp']);
        self::assertMatchesRegularExpression('~^(mailto:|https?://)~', $claims['sub']);
        $publicKey = P256::publicKey((string) Base64Url::decode($m[4]));
        self::assertNotNull($publicKey);
        self::assertSame(1, openssl_verify($m[1] . '.' . $m[2], P256::rawToDer((string) Base64Url::decode($m[3])), $publicKey, OPENSSL_ALGO_SHA256));
    }

    /** A new alert for Mira from Jonas, sent outside a request (its push waits in the queue). */
    private function alertMira(AlertType $type, int $contentId): void
    {
        $this->app()->container->get(AlertService::class)->send($this->userId('Mira'), $this->member('Jonas'), $type, 'post', $contentId, ['title' => "Alert {$contentId}"]);
    }

    private function keys(): PushKeys
    {
        return $this->app()->container->get(PushKeys::class);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }

    /**
     * @return ($full is true ? \Inferno\User\User : UserSummary)
     */
    private function member(string $username, bool $full = false): UserSummary|\Inferno\User\User
    {
        if ($this->userId($username) === 0) {
            $this->createMember($username, 'Member-pass-' . strlen($username) . '-x');
        }
        $user = $this->app()->container->get(\Inferno\User\UserRepository::class)->find($this->userId($username));
        self::assertNotNull($user);
        return $full ? $user : $user->summary();
    }
}
