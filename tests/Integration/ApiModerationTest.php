<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Forum\PrefixRepository;
use Inferno\Forum\PrefixStyle;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;

/**
 * Changing and removing content, approvals, reports, warnings and bans over
 * the REST API: with the right scope, the member's rights, and the same
 * traces as on the website.
 */
final class ApiModerationTest extends ForumTestCase
{
    private const int OFF_TOPIC = 7;

    public function testMembersChangeAndDeleteWhatTheyWroteWithTheWriteScope(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $own = $this->startThread($mira, 'Garden talk', 'What grows in shade?');
        $foreign = $this->startThread($jonas, 'Bicycle repair', 'My chain slips.');
        $reply = $this->reply($mira, $foreign, 'Check the cassette.');
        $write = $this->key('Mira', ApiScope::Write);

        $changed = $this->call('PATCH', "/threads/{$own}", ['title' => 'Shade gardening', 'tags' => ['garden', 'shade']], $write)->assertOk()->json()['data'];
        self::assertSame(['Shade gardening', ['garden', 'shade'], false], [$changed['title'], $changed['tags'], $changed['is_locked']]);
        $edited = $this->call('PATCH', "/posts/{$reply}", ['message' => 'Check the **cassette** first.'], $write)->assertOk()->json()['data'];
        self::assertSame(['Check the **cassette** first.', true], [$edited['message'], $edited['edited_at'] !== null]);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM post_revisions WHERE post_id = ?', [$reply]), 'The edit history knows the earlier version.');

        // How a thread is treated, and what others wrote, is for moderators with that scope.
        foreach ([["/threads/{$own}", ['is_locked' => true]], ["/threads/{$foreign}", ['title' => 'Mine now']], ['/posts/' . $this->thread($foreign)['first_post_id'], ['message' => 'Mine now']]] as [$path, $body]) {
            self::assertSame('insufficient_scope', $this->call('PATCH', $path, $body, $write)->assertStatus(403)->json()['code']);
        }
        self::assertSame('insufficient_scope', $this->call('DELETE', "/posts/{$reply}?permanent=1", null, $write)->assertStatus(403)->json()['code']);
        // The scope alone gives no rights.
        $scoped = $this->key('Mira', ApiScope::Moderate);
        self::assertSame('forbidden', $this->call('PATCH', "/threads/{$foreign}", ['title' => 'Mine now'], $scoped)->assertStatus(403)->json()['code']);
        $this->call('PATCH', "/threads/{$own}", ['is_sticky' => true], $scoped)->assertStatus(403);
        self::assertFalse((bool) $this->thread($own)['is_sticky']);
        self::assertSame('insufficient_scope', $this->call('PATCH', "/posts/{$reply}", ['message' => 'x'], $this->key('Mira', ApiScope::Read))->assertStatus(403)->json()['code']);

        $gone = $this->call('DELETE', "/posts/{$reply}", null, $write)->assertStatus(204);
        self::assertSame('', $gone->body());
        self::assertSame('deleted', $this->scalar('SELECT state FROM posts WHERE id = ?', [$reply]));
        $this->call('GET', "/posts/{$reply}", null, $write)->assertStatus(403);
        // As on the website, a thread others answered is no longer its author's alone.
        $this->reply($jonas, $own, 'Hostas do.');
        $this->call('DELETE', "/threads/{$own}", null, $write)->assertStatus(403);

        // Filtered words are refused in new titles as well.
        $this->app()->container->get(Settings::class)->save(['filtered_words' => 'casino', 'filtered_words_action' => 'moderate']);
        self::assertArrayHasKey('title', $this->call('PATCH', "/threads/{$own}", ['title' => 'Best casino in town'], $write)->assertStatus(422)->json()['errors']);
    }

    public function testAThreadTakesSeveralChangesAtOnceOrNone(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Garden talk', 'What grows in shade?');
        $key = $this->key('Admin', ApiScope::Moderate);
        $prefix = $this->app()->container->get(PrefixRepository::class)->save(null, 'Solved', PrefixStyle::Green, 0, [self::OFF_TOPIC]);

        $moved = $this->call('PATCH', "/threads/{$thread}", ['forum_id' => self::OFF_TOPIC, 'title' => 'Shade gardening', 'prefix_id' => $prefix, 'is_sticky' => true, 'is_sunk' => '1', 'is_locked' => true], $key)->assertOk()->json()['data'];
        self::assertSame([self::OFF_TOPIC, 'Shade gardening', $prefix, true, true, true], [$moved['forum_id'], $moved['title'], $moved['prefix_id'], $moved['is_sticky'], $moved['is_sunk'], $moved['is_locked']]);
        self::assertSame(['thread_move', 'thread_rename', 'thread_prefix', 'thread_stick', 'thread_sink', 'thread_lock'], static::$db->column('SELECT action FROM moderation_log ORDER BY id'));
        // Saying it again changes and logs nothing.
        $this->call('PATCH', "/threads/{$thread}", ['is_locked' => true, 'is_sticky' => true], $key)->assertOk();
        self::assertSame(6, (int) $this->scalar('SELECT COUNT(*) FROM moderation_log'));

        // General does not offer the prefix: nothing of the request happens.
        $refused = $this->call('PATCH', "/threads/{$thread}", ['forum_id' => self::GENERAL, 'prefix_id' => $prefix, 'is_locked' => false], $key)->assertStatus(422)->json();
        self::assertSame(['prefix_id'], array_keys($refused['errors']));
        self::assertSame([self::OFF_TOPIC, true], [(int) $this->thread($thread)['node_id'], (bool) $this->thread($thread)['is_locked']]);
        self::assertSame(6, (int) $this->scalar('SELECT COUNT(*) FROM moderation_log'));

        foreach ([['locked' => true], []] as $misspelt) {
            self::assertStringContainsString('Check the names', $this->call('PATCH', "/threads/{$thread}", $misspelt, $key)->assertStatus(422)->json()['error']);
        }
        self::assertSame(['is_locked'], array_keys($this->call('PATCH', "/threads/{$thread}", ['is_locked' => 'maybe'], $key)->assertStatus(422)->json()['errors']));
        self::assertSame(['forum_id'], array_keys($this->call('PATCH', "/threads/{$thread}", ['forum_id' => 4], $key)->assertStatus(422)->json()['errors']), 'A category holds no threads.');
        self::assertSame(['title'], array_keys($this->call('PATCH', "/threads/{$thread}", ['title' => ''], $key)->assertStatus(422)->json()['errors']));
        self::assertSame(['suggestion_status'], array_keys($this->call('PATCH', "/threads/{$thread}", ['suggestion_status' => 'done'], $key)->assertStatus(422)->json()['errors']));
    }

    public function testSuggestionsGetTheTeamsAnswer(): void
    {
        $mira = $this->memberClient('Mira');
        $first = $this->startThread($mira, 'A dark theme', 'For the evening.', self::SUGGESTIONS);
        $second = $this->startThread($mira, 'Dark colours please', 'My eyes!', self::SUGGESTIONS);
        $key = $this->key('Admin', ApiScope::Moderate);

        $planned = $this->call('PATCH', "/threads/{$first}", ['suggestion_status' => 'planned', 'suggestion_note' => 'In the next version.'], $key)->assertOk()->json()['data'];
        self::assertSame('planned', $planned['suggestion']['status']);
        self::assertStringContainsString('In the next version.', (string) $this->scalar("SELECT data FROM thread_events WHERE thread_id = ? AND event = 'status'", [$first]));
        self::assertSame(['duplicate_of'], array_keys($this->call('PATCH', "/threads/{$second}", ['suggestion_status' => 'duplicate'], $key)->assertStatus(422)->json()['errors']));
        self::assertSame('duplicate', $this->call('PATCH', "/threads/{$second}", ['suggestion_status' => 'duplicate', 'duplicate_of' => $first], $key)->assertOk()->json()['data']['suggestion']['status']);
        self::assertSame($first, (int) $this->thread($second)['duplicate_of']);
        // The author does not decide on it.
        $this->call('PATCH', "/threads/{$first}", ['suggestion_status' => 'done'], $this->key('Mira', ApiScope::Moderate))->assertStatus(403);
    }

    public function testModeratorsDeleteAndRestore(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Garden talk', 'What grows in shade?');
        $reply = $this->reply($mira, $thread, 'Anyone?');
        $key = $this->key('Admin', ApiScope::Moderate);

        $this->call('DELETE', "/posts/{$reply}", ['reason' => 'Bumping', 'tell_author' => true], $key)->assertStatus(204);
        self::assertSame('Bumping', $this->scalar("SELECT reason FROM deletion_log WHERE content_type = 'post' AND content_id = ?", [$reply]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'deleted'"));
        self::assertSame('deleted', $this->call('GET', "/posts/{$reply}", null, $this->key('Admin', ApiScope::Read))->assertOk()->json()['data']['state']);
        self::assertSame('conflict', $this->call('DELETE', "/posts/{$reply}", null, $key)->assertStatus(409)->json()['code']);
        self::assertSame('visible', $this->call('POST', "/posts/{$reply}/restore", [], $key)->assertOk()->json()['data']['state']);
        $this->call('POST', "/posts/{$reply}/restore", [], $key)->assertStatus(409);

        $this->call('DELETE', "/threads/{$thread}?reason=Off+topic", null, $key)->assertStatus(204);
        self::assertSame(['deleted', 'Off topic'], [$this->thread($thread)['state'], $this->scalar("SELECT reason FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$thread])]);
        self::assertSame('visible', $this->call('POST', "/threads/{$thread}/restore", [], $key)->assertOk()->json()['data']['state']);
        $this->call('DELETE', "/threads/{$thread}?permanent=1", null, $key)->assertStatus(204);
        self::assertSame([], $this->thread($thread));
        $this->call('DELETE', "/threads/{$thread}", null, $key)->assertStatus(404);
    }

    public function testWaitingPostsAreApprovedOrRejected(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Garden talk', 'What grows in shade?');
        $this->app()->container->get(Settings::class)->save(['filtered_words' => 'casino', 'filtered_words_action' => 'moderate']);
        $reply = $this->reply($mira, $thread, 'Visit my casino');
        static::$db->update('nodes', ['moderate_threads' => 1], ['id' => self::OFF_TOPIC]);
        $new = $this->startThread($mira, 'Hello there', 'I am new.', self::OFF_TOPIC);
        $opening = (int) $this->thread($new)['first_post_id'];
        $key = $this->key('Admin', ApiScope::Moderate);

        $queue = $this->call('GET', '/moderation/approvals', null, $key)->assertOk()->json();
        self::assertSame([[$reply, false], [$opening, true]], array_map(static fn (array $e): array => [$e['post']['id'], $e['is_thread']], $queue['data']));
        self::assertStringContainsString('casino', $queue['data'][0]['reason']);
        self::assertSame(['Garden talk', 2], [$queue['data'][0]['thread']['title'], $queue['meta']['total']]);
        self::assertSame([$opening], array_column(array_column($this->call('GET', '/moderation/approvals?forum_id=' . self::OFF_TOPIC, null, $key)->json()['data'], 'post'), 'id'));
        $this->call('GET', '/moderation/approvals?forum_id=999', null, $key)->assertStatus(422);

        self::assertSame('visible', $this->call('POST', "/posts/{$opening}/approve", [], $key)->assertOk()->json()['data']['state']);
        self::assertSame('visible', $this->thread($new)['state']);
        self::assertSame('conflict', $this->call('POST', "/posts/{$opening}/approve", [], $key)->assertStatus(409)->json()['code']);
        $this->call('POST', "/posts/{$reply}/reject", ['reason' => 'Advertising', 'tell_author' => true], $key)->assertStatus(204);
        self::assertSame('deleted', $this->scalar('SELECT state FROM posts WHERE id = ?', [$reply]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'rejected'"));
        self::assertSame([], $this->call('GET', '/moderation/approvals', null, $key)->assertOk()->json()['data']);

        // Authors see what waits, but do not decide on it.
        $waiting = $this->reply($mira, $thread, 'My casino again');
        $this->call('POST', "/posts/{$waiting}/approve", [], $this->key('Mira', ApiScope::Moderate))->assertStatus(403);
        $this->call('GET', '/moderation/approvals', null, $this->key('Mira', ApiScope::Moderate))->assertStatus(403);
    }

    public function testReportsAreFiledHandedOnAndClosed(): void
    {
        $mira = $this->memberClient('Mira');
        $this->memberClient('Jonas');
        $post = (int) $this->thread($this->startThread($mira, 'Garden talk', 'Buy my seeds!'))['first_post_id'];
        $jonas = $this->key('Jonas', ApiScope::Write);
        $key = $this->key('Admin', ApiScope::Moderate);

        $this->call('POST', "/posts/{$post}/report", ['reason' => 'Advertising'], $jonas)->assertStatus(204);
        $this->call('POST', "/posts/{$post}/report", ['reason' => 'Advertising'], $jonas)->assertStatus(422);
        $this->call('POST', "/posts/{$post}/report", ['reason' => 'My own post'], $this->key('Mira', ApiScope::Write))->assertStatus(403);

        $list = $this->call('GET', '/moderation/reports', null, $key)->assertOk()->json();
        self::assertSame([1, 'open', ['type' => 'post', 'id' => $post, 'title' => 'Garden talk'], null], [$list['meta']['total'], $list['data'][0]['state'], $list['data'][0]['content'], $list['data'][0]['assigned_to']]);
        $id = $list['data'][0]['id'];
        $report = $this->call('GET', "/moderation/reports/{$id}", null, $key)->assertOk()->json()['data'];
        self::assertSame([['Advertising', true, ['message' => 'Buy my seeds!']]], array_map(static fn (array $c): array => [$c['message'], $c['is_report'], $c['reported']], $report['comments']));

        self::assertSame(1, $this->call('PATCH', "/moderation/reports/{$id}", ['assigned_to' => 1], $key)->assertOk()->json()['data']['assigned_to']);
        self::assertSame(['assigned_to'], array_keys($this->call('PATCH', "/moderation/reports/{$id}", ['assigned_to' => $this->userId('Jonas')], $key)->assertStatus(422)->json()['errors']));
        $closed = $this->call('PATCH', "/moderation/reports/{$id}", ['state' => 'resolved', 'comment' => 'Talked to them.'], $key)->assertOk()->json()['data'];
        self::assertSame(['resolved', 1, 'Talked to them.'], [$closed['state'], $closed['resolved_by'], array_last($closed['comments'])['message']]);
        $this->call('PATCH', "/moderation/reports/{$id}", ['assigned_to' => 0], $key)->assertStatus(409);
        $this->call('PATCH', "/moderation/reports/{$id}", ['note' => 'x'], $key)->assertStatus(422);
        self::assertSame([1, 0], array_map(fn (string $f): int => $this->call('GET', "/moderation/reports?filter={$f}", null, $key)->json()['meta']['total'], ['resolved', 'open']));

        $this->call('GET', '/moderation/reports', null, $this->key('Jonas', ApiScope::Moderate))->assertStatus(403);
        $this->call('GET', "/moderation/reports/{$id}", null, $this->key('Jonas', ApiScope::Moderate))->assertStatus(403);
        $this->call('GET', '/moderation/reports', null, $this->key('Admin', ApiScope::Write))->assertStatus(403);
    }

    public function testMembersAreWarnedAndBanned(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'), 'Garden talk', 'You are all fools');
        $post = (int) $this->thread($thread)['first_post_id'];
        $mira = $this->userId('Mira');
        $key = $this->key('Admin', ApiScope::Moderate);

        $given = $this->call('POST', "/members/{$mira}/warnings", ['reason' => 'Insults', 'points' => 2, 'days' => 30, 'post_id' => $post, 'staff_note' => 'Second time'], $key)->assertStatus(201)->json();
        self::assertSame(['Insults', 2, $post, true, 2, []], [$given['data']['reason'], $given['data']['points'], $given['data']['post_id'], $given['data']['counts'], $given['meta']['points'], $given['meta']['consequences']]);
        self::assertSame(['reason'], array_keys($this->call('POST', "/members/{$mira}/warnings", ['points' => 2], $key)->assertStatus(422)->json()['errors']));
        self::assertSame(['reason_id'], array_keys($this->call('POST', "/members/{$mira}/warnings", ['reason_id' => 999], $key)->assertStatus(422)->json()['errors']));
        self::assertSame(['post_id'], array_keys($this->call('POST', "/members/{$mira}/warnings", ['reason' => 'Insults', 'post_id' => 999_999], $key)->assertStatus(422)->json()['errors']));
        self::assertSame(2, $this->call('GET', "/members/{$mira}/warnings", null, $key)->assertOk()->json()['meta']['points']);
        self::assertNotNull($this->call('POST', "/warnings/{$given['data']['id']}/withdraw", [], $key)->assertOk()->json()['data']['withdrawn_at']);
        $this->call('POST', "/warnings/{$given['data']['id']}/withdraw", [], $key)->assertStatus(409);
        self::assertSame(0, $this->call('GET', "/members/{$mira}/warnings", null, $key)->json()['meta']['points']);
        self::assertIsList($this->call('GET', '/moderation/warning-reasons', null, $key)->assertOk()->json()['data']);

        self::assertNull($this->call('GET', "/members/{$mira}/ban", null, $key)->assertOk()->json()['data']);
        $ban = $this->call('PUT', "/members/{$mira}/ban", ['days' => 7, 'reason' => 'Insults'], $key)->assertOk()->json()['data'];
        self::assertSame(['Insults', 1, gmdate('Y-m-d\TH:i:s\Z', $this->clock->timestamp() + 7 * 86_400)], [$ban['reason'], $ban['banned_by'], $ban['expires_at']]);
        self::assertTrue((bool) $this->scalar('SELECT is_banned FROM users WHERE id = ?', [$mira]));
        self::assertNull($this->call('PUT', "/members/{$mira}/ban", ['days' => 0, 'reason' => 'Insults'], $key)->assertOk()->json()['data']['expires_at']);
        self::assertSame(['days', 'reason'], array_keys($this->call('PUT', "/members/{$mira}/ban", [], $key)->assertStatus(422)->json()['errors']));
        $this->call('DELETE', "/members/{$mira}/ban", null, $key)->assertStatus(204);
        self::assertFalse((bool) $this->scalar('SELECT is_banned FROM users WHERE id = ?', [$mira]));
        self::assertSame(['member_warn', 'warning_withdraw', 'member_ban', 'member_ban', 'member_unban'], array_column(array_reverse($this->call('GET', '/moderation/log', null, $key)->assertOk()->json()['data']), 'action'));

        // Not the team, not oneself, and not by a member without the right.
        $this->createMember('Moni', group: SystemGroup::Moderator->value);
        $moderator = $this->key('Moni', ApiScope::Moderate);
        $this->call('PUT', '/members/1/ban', ['days' => 1, 'reason' => 'Coup'], $moderator)->assertStatus(403);
        $this->call('POST', '/members/1/warnings', ['reason' => 'Coup'], $moderator)->assertStatus(403);
        $this->call('PUT', '/members/' . $this->userId('Moni') . '/ban', ['days' => 1, 'reason' => 'Holiday'], $moderator)->assertStatus(403);
        foreach (["/members/{$mira}/warnings", "/members/{$mira}/ban", '/moderation/log', '/moderation/warning-reasons'] as $path) {
            $this->call('GET', $path, null, $this->key('Mira', ApiScope::Moderate))->assertStatus(403);
        }
        // Rights that wait for two-step verification wait here as well.
        $this->call('GET', '/moderation/reports', null, $moderator)->assertOk();
        $this->app()->container->get(Settings::class)->save(['staff_two_step' => true]);
        $this->call('GET', '/moderation/reports', null, $moderator)->assertStatus(403);
    }

    public function testOnlyStaffGiveTheirOwnKeysTheModerateScope(): void
    {
        $this->createMember('Moni', 'Member-pass-4-x', SystemGroup::Moderator->value);
        $moni = $this->newClient();
        $moni->login('Moni', 'Member-pass-4-x');
        $moni->get('/account/api-keys')->assertOk()->assertSee('value="moderate"');
        $moni->post('/account/api-keys', ['name' => 'Helper', 'scopes' => ['moderate'], 'expires_days' => '30'])->assertOk();
        self::assertSame('read,moderate', $this->scalar("SELECT scopes FROM api_keys WHERE name = 'Helper'"));

        $mira = $this->memberClient('Mira');
        static::$db->upsert('permission_entries', ['group_id' => SystemGroup::Registered->value, 'node_id' => 0, 'permission' => Permission::CreateApiKeys->value, 'value' => PermissionValue::Allow->value], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $mira->get('/account/api-keys')->assertOk()->assertDontSee('value="moderate"');
        $mira->post('/account/api-keys', ['name' => 'Sneaky', 'scopes' => ['moderate'], 'expires_days' => '30'])->assertOk();
        self::assertSame('read', $this->scalar("SELECT scopes FROM api_keys WHERE name = 'Sneaky'"));
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function call(string $method, string $path, ?array $body, string $key): TestResponse
    {
        return $this->newClient()->json($method, '/api/v1' . $path, $body, ['Authorization' => 'Bearer ' . $key]);
    }

    private function key(string $username, ApiScope ...$scopes): string
    {
        return $this->app()->container->get(ApiKeys::class)->create('Test key', $this->userId($username), array_values($scopes), 0, 1)[0];
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
