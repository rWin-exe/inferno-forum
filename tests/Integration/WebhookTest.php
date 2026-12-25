<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Queue\JobRunner;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\BoardDirectory;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Inferno\Webhook\WebhookSignature;
use Time\Duration;

/**
 * Webhooks: what is sent (public content only), how it is signed, where the
 * board may connect, retries and the delivery log, and who manages them.
 */
final class WebhookTest extends ForumTestCase
{
    private const string URL = 'https://hooks.example.com/inferno';

    public function testNewPublicThreadsAndRepliesAreSentSigned(): void
    {
        $secret = $this->createWebhook(['thread.created', 'post.created']);
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Release 2.0 is out', 'Read the **notes**.');

        self::assertCount(1, $this->webhooks->requests, 'Sent right after the response.');
        $request = $this->webhooks->requests[0];
        self::assertSame(self::URL, $request['url']);
        self::assertSame(['host' => 'hooks.example.com', 'port' => 443, 'ip' => '93.184.215.14'], $request['target'], 'The checked address is the one connected to.');
        self::assertSame('thread.created', $request['headers']['X-Inferno-Event']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $request['headers']['X-Inferno-Delivery']);
        self::assertTrue(WebhookSignature::verify($secret, $request['headers']['X-Inferno-Signature'], $request['body'], $this->clock->timestamp()));

        $body = json_decode($request['body'], true);
        self::assertSame(['thread.created', 'Release 2.0 is out', 'Read the **notes**.'], [$body['event'], $body['data']['thread']['title'], $body['data']['post']['message']]);
        self::assertSame($request['headers']['X-Inferno-Delivery'], $body['delivery']);
        self::assertSame(BoardDirectory::url() . "/threads/{$thread}/release-2-0-is-out", $body['data']['thread']['url']);

        $this->reply($this->memberClient('Jonas'), $thread, 'Congratulations!');
        self::assertSame('post.created', $this->webhooks->requests[1]['headers']['X-Inferno-Event']);
        self::assertSame('Congratulations!', json_decode($this->webhooks->requests[1]['body'], true)['data']['post']['message']);
        self::assertSame([200, 200], array_map(intval(...), static::$db->column('SELECT status FROM webhook_deliveries ORDER BY id')));
    }

    public function testThreadsCarryWhatTheySayToTheFieldsOfTheirForum(): void
    {
        $this->createWebhook(['thread.created']);
        $price = static::$db->insert('thread_fields', ['title' => 'Price', 'field_type' => 'number', 'unit' => '€', 'decimals' => 2, 'created_at' => $this->clock->timestamp()]);
        static::$db->insert('thread_field_nodes', ['field_id' => $price, 'node_id' => self::GENERAL], idColumn: null);
        $this->memberClient('Mira')->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'A lamp', 'message' => 'It lights up.', "field_{$price}" => '49,90'])->assertRedirect('/threads/');
        $sent = json_decode($this->webhooks->requests[0]['body'], true);
        self::assertSame([['id' => $price, 'title' => 'Price', 'value' => 49.9, 'text' => "49.90\u{A0}€"]], $sent['data']['thread']['fields']);

        // The other server gets the same names and numbers whatever language the author reads.
        static::$db->insert('content_translations', ['content_type' => 'thread_field', 'content_id' => $price, 'field' => 'title', 'locale' => 'de', 'text' => 'Preis', 'source' => 'Price', 'updated_at' => 1], idColumn: null);
        $this->cache->clear();
        $jonas = $this->memberClient('Jonas');
        static::$db->update('users', ['locale' => 'de'], ['username' => 'Jonas']);
        $jonas->get('/forums/' . self::GENERAL . '/post-thread')->assertOk()->assertSee('Preis');
        $jonas->post('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Ein Tisch', 'message' => 'Aus Holz.', "field_{$price}" => '19,5'])->assertRedirect('/threads/');
        $sent = json_decode(array_last($this->webhooks->requests)['body'] ?? '', true);
        self::assertSame([['id' => $price, 'title' => 'Price', 'value' => 19.5, 'text' => "19.50\u{A0}€"]], $sent['data']['thread']['fields']);
    }

    public function testNothingFromPrivateForumsOrUnapprovedContentIsSent(): void
    {
        $this->createWebhook(['thread.created', 'post.created']);
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Guest->value, 3, ['forum.view' => PermissionValue::Never]);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $mira = $this->memberClient('Mira');
        $this->startThread($mira, 'Members only', 'Not for the public', node: 3);

        static::$db->update('nodes', ['moderate_threads' => true], ['id' => self::GENERAL]);
        $this->startThread($this->memberClient('Jonas'), 'Awaiting approval');
        self::assertSame([], $this->webhooks->requests);
    }

    /** A copy of the board elsewhere stays right: what changes is sent again, and what guests can no longer read is taken back. */
    public function testChangesAndRemovalsAreSent(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Garden talk', 'What grows in shade?');
        $reply = $this->reply($mira, $thread, 'Hostas do.');
        $admin = $this->adminClient();
        $this->createWebhook(['thread.updated', 'thread.deleted', 'post.updated', 'post.deleted']);

        $mira->post("/posts/{$reply}/edit", ['message' => 'Hostas and ferns do.'])->assertRedirect();
        self::assertSame([['post.updated', 'Hostas and ferns do.']], $this->sent(static fn (array $data): mixed => $data['post']['message']));

        // Several changes of one request are one event, and what stays the same is none.
        $first = (int) $this->thread($thread)['first_post_id'];
        $mira->post("/posts/{$first}/edit", ['message' => 'What grows in deep shade?', 'title' => 'Shade gardening'])->assertRedirect();
        self::assertSame([['thread.updated', ['title']], ['post.updated', null]], $this->sent(static fn (array $data): mixed => $data['changes'] ?? null));
        $admin->post("/threads/{$thread}/moderate", ['action' => 'lock'])->assertRedirect();
        $admin->post("/threads/{$thread}/moderate", ['action' => 'lock'])->assertRedirect();
        $admin->post("/threads/{$thread}/tags", ['tags' => 'garden, shade'])->assertRedirect();
        self::assertSame([['thread.updated', [['is_locked'], true]], ['thread.updated', [['tags'], true]]], $this->sent(static fn (array $data): mixed => [$data['changes'], $data['thread']['is_locked']]));
        self::assertSame([], $this->sent());

        $admin->post("/posts/{$reply}/delete", ['reason' => 'Off topic'])->assertRedirect();
        self::assertSame([['post.deleted', ['post' => ['id' => $reply, 'thread_id' => $thread]]]], $this->sent(), 'Only what identifies it.');
        $admin->post("/posts/{$reply}/restore")->assertRedirect();
        self::assertSame([['post.updated', $reply]], $this->sent(static fn (array $data): mixed => $data['post']['id']));

        // Moved where guests cannot read, it is gone for them, and back afterwards.
        static::$db->upsert('permission_entries', ['group_id' => SystemGroup::Guest->value, 'node_id' => 7, 'permission' => 'forum.view', 'value' => PermissionValue::Never->value], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $admin->post("/threads/{$thread}/moderate", ['action' => 'move', 'node_id' => '7'])->assertRedirect();
        self::assertSame([['thread.deleted', ['thread' => ['id' => $thread, 'forum_id' => self::GENERAL]]]], $this->sent());
        $mira->post("/posts/{$first}/edit", ['message' => 'Hidden from guests.']);
        $admin->post("/threads/{$thread}/moderate", ['action' => 'unlock'])->assertRedirect();
        self::assertSame([], $this->sent(), 'Nothing from a forum guests cannot read.');
        $admin->post("/threads/{$thread}/moderate", ['action' => 'move', 'node_id' => (string) self::GENERAL])->assertRedirect();
        self::assertSame([['thread.updated', ['state']]], $this->sent(static fn (array $data): mixed => $data['changes']));

        $admin->post("/posts/{$first}/delete", ['hard' => '1'])->assertRedirect();
        self::assertSame([['thread.deleted', $thread]], $this->sent(static fn (array $data): mixed => $data['thread']['id']), 'Its posts go with it.');
    }

    public function testMergedAndErasedContentIsTakenBack(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $target = $this->startThread($jonas, 'Bicycle repair', 'My chain slips.');
        $source = $this->startThread($jonas, 'Bicycle chain', 'It slips.');
        $kept = $this->startThread($mira, 'Shade gardening', 'What grows?');
        $reply = $this->reply($mira, $target, 'Check the cassette.');
        $admin = $this->adminClient();
        $this->createWebhook(['thread.created', 'thread.updated', 'thread.deleted', 'post.updated', 'post.deleted', 'member.deleted']);

        $admin->post('/mod/threads/merge', ['ids' => [$target, $source], 'target' => $target])->assertRedirect("/threads/{$target}");
        self::assertNull($this->scalar('SELECT id FROM threads WHERE id = ?', [$source]));
        $sent = $this->sent(static fn (array $data): mixed => [$data['thread']['id'], $data['changes'] ?? null]);
        sort($sent);
        self::assertSame([['thread.deleted', [$source, null]], ['thread.updated', [$target, ['posts']]]], $sent);

        // An erased member with everything they wrote.
        $id = (int) $this->scalar("SELECT id FROM users WHERE username = 'Mira'");
        $this->app()->container->get(Settings::class)->save(['deleted_member_content' => 'remove']);
        $admin->post("/admin/members/{$id}/delete", ['confirm_username' => 'Mira'])->assertRedirect('/admin/members');
        $sent = $this->sent(static fn (array $data): mixed => $data['member']['id'] ?? $data['thread']['id'] ?? $data['post']['id']);
        self::assertSame([['member.deleted', $id], ['thread.deleted', $kept], ['post.deleted', $reply]], $sent);
    }

    /** Batch changes run after the response, and so does what they announce. */
    public function testWhatABatchApprovesAndMovesIsSent(): void
    {
        static::$db->update('nodes', ['moderate_threads' => 1], ['id' => 7]);
        $thread = $this->startThread($this->memberClient('Mira'), 'Hello there', 'I am new.', 7);
        self::assertSame('moderated', $this->thread($thread)['state']);
        $this->createWebhook(['thread.created', 'thread.updated']);
        $admin = $this->adminClient();
        $admin->post('/admin/batch/threads', ['node_ids' => ['7'], 'state' => 'moderated', 'action' => 'approve'])->assertRedirect();
        self::assertSame('visible', $this->thread($thread)['state']);
        self::assertSame([['thread.created', $thread]], $this->sent(static fn (array $data): mixed => $data['thread']['id']));
        $admin->post('/admin/batch/threads', ['node_ids' => ['7'], 'state' => 'visible', 'action' => 'lock'])->assertRedirect();
        self::assertSame([['thread.updated', ['is_locked']]], $this->sent(static fn (array $data): mixed => $data['changes']));
    }

    public function testNewMembersAreAnnouncedOnceTheirAccountIsActive(): void
    {
        $this->createWebhook(['member.joined']);
        $client = $this->newClient();
        $form = $client->get('/register')->assertOk();
        // Forms submitted faster than a person could fill them in are refused.
        $this->clock->advance(Duration::fromSeconds(10));
        $client->post('/register', [
            ...$this->registrationFields($form),
            'username' => 'Newcomer',
            'email' => 'newcomer@example.test',
            'password' => 'A-good-passphrase-7',
            'password_confirmation' => 'A-good-passphrase-7',
            'website' => '',
        ])->assertRedirect('/');
        self::assertNotNull($this->row("SELECT id FROM users WHERE username = 'Newcomer' AND state = 'valid'"));
        self::assertCount(1, $this->webhooks->requests);
        $body = json_decode($this->webhooks->requests[0]['body'], true);
        self::assertSame(['member.joined', 'Newcomer'], [$body['event'], $body['data']['member']['username']]);
        self::assertArrayNotHasKey('email', $body['data']['member'], 'No personal data beyond the public profile.');
    }

    public function testFailuresAreRetriedOrLoggedAndPrivateAddressesRefused(): void
    {
        $this->createWebhook(['thread.created']);
        $mira = $this->memberClient('Mira');

        // A receiver that is down: logged, and tried again later.
        $this->webhooks->answer(503);
        $this->startThread($mira, 'First');
        self::assertSame(1, (int) $this->scalar('SELECT attempts FROM jobs'));
        $this->clock->advance(Duration::fromSeconds(61));
        $this->app()->container->get(JobRunner::class)->run(10, 5.0);
        self::assertSame([503, 200], array_map(intval(...), static::$db->column('SELECT status FROM webhook_deliveries ORDER BY id')));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM jobs'));

        // A refusal is logged but not retried.
        $this->webhooks->answer(410);
        $this->startThread($mira, 'Second');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM jobs'));

        // A name that resolves into a private network is never connected to.
        $this->webhooks->addresses['hooks.example.com'] = ['93.184.215.14', '10.0.0.5'];
        $before = count($this->webhooks->requests);
        $this->startThread($mira, 'Third');
        self::assertCount($before, $this->webhooks->requests);
        self::assertStringContainsString('not publicly routable', (string) $this->scalar('SELECT error FROM webhook_deliveries ORDER BY id DESC LIMIT 1'));
    }

    public function testRetriesSpreadOverHalfADayAndAReceiverThatKeepsFailingIsTurnedOff(): void
    {
        $this->createWebhook(['thread.created']);
        $id = (int) $this->scalar('SELECT MAX(id) FROM webhooks');
        $mira = $this->memberClient('Mira');

        // Down for a while: tried again after 1 minute, then after 5.
        $this->webhooks->answer(503, 503);
        $this->startThread($mira, 'Down for a while');
        $failedAt = static fn (): int => (int) static::$db->scalar('SELECT MAX(created_at) FROM webhook_deliveries');
        self::assertSame($failedAt() + 60, (int) $this->scalar('SELECT available_at FROM jobs'));
        $this->clock->advance(Duration::fromSeconds(61));
        $this->app()->container->get(JobRunner::class)->run(10, 5.0);
        self::assertSame($failedAt() + 300, (int) $this->scalar('SELECT available_at FROM jobs'));
        static::$db->execute('DELETE FROM jobs');

        // Ten failed deliveries in a row turn it off, with the reason.
        $this->webhooks->answer(...array_fill(0, 8, 410));
        foreach (range(1, 8) as $i) {
            $this->startThread($mira, "Gone {$i}");
        }
        $webhook = $this->row('SELECT is_active, failures, disabled_reason FROM webhooks WHERE id = ?', [$id]);
        self::assertNotNull($webhook);
        self::assertFalse((bool) $webhook['is_active']);
        self::assertSame(10, (int) $webhook['failures']);
        self::assertSame('HTTP 410', $webhook['disabled_reason']);
        $before = count($this->webhooks->requests);
        $this->startThread($mira, 'Not sent');
        self::assertCount($before, $this->webhooks->requests);

        $admin = $this->adminClient();
        $admin->get('/admin/system')->assertOk()->assertSee('1 webhook was turned off after deliveries kept failing');
        $admin->get("/admin/webhooks/{$id}")->assertOk()->assertSee('after 10 deliveries in a row failed');
        // Turned on again by hand: counted afresh.
        $admin->post("/admin/webhooks/{$id}", ['url' => self::URL, 'events' => ['thread.created'], 'is_active' => '1'])->assertRedirect();
        self::assertSame(['1', '0', ''], array_map(strval(...), array_values((array) $this->row('SELECT is_active, failures, disabled_reason FROM webhooks WHERE id = ?', [$id]))));
    }

    public function testAdministratorsManageWebhooksAndTheirSecrets(): void
    {
        $admin = $this->adminClient();
        foreach (['http://hooks.example.com/x', 'https://user:pw@hooks.example.com/x', 'not a url'] as $url) {
            $admin->post('/admin/webhooks', ['url' => $url, 'events' => ['thread.created'], 'is_active' => '1'], ['Referer' => 'http://localhost/admin/webhooks'])->assertRedirect('/admin/webhooks');
        }
        $admin->post('/admin/webhooks', ['url' => self::URL, 'is_active' => '1'], ['Referer' => 'http://localhost/admin/webhooks'])->assertRedirect('/admin/webhooks');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM webhooks'));

        $secret = $this->createWebhook(['thread.created']);
        $id = (int) $this->scalar('SELECT id FROM webhooks');
        self::assertStringNotContainsString($secret, (string) $this->scalar('SELECT secret FROM webhooks'), 'Stored encrypted.');

        // "Send test" delivers a ping, also for events the webhook did not choose.
        $admin->post("/admin/webhooks/{$id}/test")->assertRedirect("/admin/webhooks/{$id}");
        self::assertSame('ping', $this->webhooks->requests[0]['headers']['X-Inferno-Event']);
        $admin->get("/admin/webhooks/{$id}")->assertOk()->assertSee('ping')->assertSee('>200<');

        // A new secret replaces the old one.
        $page = $admin->post("/admin/webhooks/{$id}/secret")->assertOk();
        self::assertSame(1, preg_match('/(whsec_[A-Za-z0-9_-]{43})/', $page->body(), $m));
        $admin->post("/admin/webhooks/{$id}/test");
        $last = $this->webhooks->requests[1];
        self::assertTrue(WebhookSignature::verify($m[1], $last['headers']['X-Inferno-Signature'], $last['body'], $this->clock->timestamp()));
        self::assertFalse(WebhookSignature::verify($secret, $last['headers']['X-Inferno-Signature'], $last['body'], $this->clock->timestamp()));

        // Switched off: nothing is sent.
        $admin->post("/admin/webhooks/{$id}", ['url' => self::URL, 'events' => ['thread.created']])->assertRedirect("/admin/webhooks/{$id}");
        $this->startThread($this->memberClient('Mira'), 'Quiet');
        self::assertCount(2, $this->webhooks->requests);

        $admin->post("/admin/webhooks/{$id}/delete")->assertRedirect('/admin/webhooks');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM webhook_deliveries'));
        self::assertSame(['webhook_create', 'webhook_secret', 'webhook_update', 'webhook_delete'], static::$db->column("SELECT action FROM admin_log WHERE target_type = 'webhook' ORDER BY id"));
    }

    public function testOnlyFullAdministratorsManageWebhooks(): void
    {
        $helper = $this->createMember('Helper', 'Member-pass-6-x');
        $group = static::$db->insert('user_groups', ['title' => 'Settings helpers', 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => true, 'created_at' => $this->clock->timestamp()]);
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries($group, 0, ['admin.access' => PermissionValue::Allow, 'admin.settings' => PermissionValue::Allow]);
        $this->app()->container->get(UserRepository::class)->setGroups($helper->id, SystemGroup::Registered->value, [$group]);
        $permissions->rebuildAll();
        $client = $this->newClient();
        $client->login('Helper', 'Member-pass-6-x');
        $client->get('/admin/webhooks')->assertStatus(403);
        $client->post('/admin/webhooks', ['url' => self::URL, 'events' => ['thread.created'], 'is_active' => '1'])->assertStatus(403);
    }

    /**
     * What was sent since the last look.
     *
     * @param (\Closure(array<string, mixed>): mixed)|null $of the part of the data to compare
     * @return list<array{0: string, 1: mixed}>
     */
    private function sent(?\Closure $of = null): array
    {
        $sent = array_map(static function (array $request) use ($of): array {
            $body = json_decode($request['body'], true);
            return [$body['event'], $of === null ? $body['data'] : $of($body['data'])];
        }, $this->webhooks->requests);
        $this->webhooks->requests = [];
        return $sent;
    }

    /**
     * @param list<string> $events
     */
    private function createWebhook(array $events): string
    {
        $page = $this->adminClient()->post('/admin/webhooks', ['url' => self::URL, 'events' => $events, 'is_active' => '1'])->assertOk();
        self::assertSame(1, preg_match('/<code class="api-key-value" id="webhook-secret">(whsec_[A-Za-z0-9_-]{43})<\/code>/', $page->body(), $m), 'The secret is shown once.');
        return $m[1];
    }
}
