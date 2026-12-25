<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Member\OnlineRecord;
use Inferno\Member\OnlineService;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestResponse;
use Inferno\User\SystemGroup;
use Time\Duration;

/**
 * The record of visitors online at once, who else is reading a thread or
 * forum, and "Who posted?" for a thread.
 */
final class OnlineAndPostersTest extends ForumTestCase
{
    public function testTheRecordOfVisitorsOnlineOnlyRises(): void
    {
        $this->guests(5, 0, 0);
        $this->robot();
        $member = $this->memberClient('Ada');
        $expected = $this->onlineNow();
        self::assertSame((int) $this->scalar('SELECT COUNT(*) FROM visitor_activity') - 1, $expected, 'robots do not count');

        $member->get('/')->assertOk()->assertSee('Most online at once');
        $record = $this->app()->container->get(OnlineRecord::class)->get();
        self::assertSame(['count' => $expected, 'at' => $this->clock->timestamp()], $record);
        self::assertSame(sprintf('%010d:%d', $expected, $this->clock->timestamp()), $this->scalar("SELECT value FROM system_state WHERE name = 'online.record'"));

        // Fewer visitors leave the record alone, including when it is asked to go down.
        $this->execute("DELETE FROM visitor_activity WHERE visitor_key IN ('g:test-0', 'g:test-1', 'g:test-2')");
        $this->pass();
        $member->get('/')->assertOk();
        $this->app()->container->get(OnlineRecord::class)->observe(2);
        self::assertSame($expected, $this->app()->container->get(OnlineRecord::class)->get()['count']);

        // More visitors raise it, and the board index shows the new number.
        $this->guests(12, 0, 0, 'more');
        $this->pass();
        $now = $this->onlineNow();
        $page = $member->get('/')->assertOk();
        self::assertSame($now, $this->app()->container->get(OnlineRecord::class)->get()['count']);
        self::assertMatchesRegularExpression('~Most online at once</dt><dd>' . $now . ' <time~', $page->body());

        // A count that was raised elsewhere in the meantime is not lowered by a stale view.
        $this->execute("UPDATE system_state SET value = ? WHERE name = 'online.record'", [sprintf('%010d:%d', 99, 1)]);
        $this->app()->container->get(OnlineRecord::class)->observe($now + 1);
        self::assertSame(sprintf('%010d:%d', 99, 1), $this->scalar("SELECT value FROM system_state WHERE name = 'online.record'"));
    }

    public function testWhoIsOnlineCanBeNarrowedDown(): void
    {
        $this->guests(3, 0, 0);
        $this->robot();
        $ada = $this->memberClient('Ada');
        $this->memberClient('Hidden Hilda')->get('/')->assertOk();
        static::$db->update('users', ['show_online' => false], ['username' => 'Hidden Hilda']);
        $shown = static fn (TestClient $client, string $kind): array => array_map(
            // Without the avatar in front of a member's name.
            static fn (string $row): string => trim(strip_tags((string) preg_replace('~<span class="avatar.*?</span></span>~s', '', $row))),
            preg_match_all('~<tr>\s*<td>(.*?)</td>~s', $client->get('/online' . ($kind === '' ? '' : "?show={$kind}"))->assertOk()->body(), $m) > 0 ? $m[1] : [],
        );

        $everyone = $shown($ada, '');
        self::assertContains('Bingbot', $everyone);
        self::assertContains('Guest', $everyone);
        self::assertNotContains('Hidden Hilda', $everyone);
        self::assertSame(['Ada'], array_values(array_unique($shown($ada, 'members'))));
        self::assertSame(['Guest'], array_values(array_unique($shown($ada, 'guests'))));
        self::assertSame(['Bingbot'], $shown($ada, 'robots'));
        $ada->get('/online?show=robots')->assertSee('href="/online?show=robots" aria-current="page"');

        // Those who manage members see everyone, and an empty list says so.
        self::assertContains('Hidden Hilda', $shown($this->adminClient(), 'members'));
        $this->execute('DELETE FROM visitor_activity WHERE is_robot = ?', [true]);
        $ada->get('/online?show=robots')->assertOk()->assertSee('Nobody at the moment');
    }

    public function testOthersReadingAThreadOrItsForumAreShown(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Reading together tonight');
        $url = $this->newClient()->get("/threads/{$thread}")->assertRedirect()->location();
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');
        $this->execute("UPDATE users SET show_online = 0 WHERE username = 'Lena'");

        $this->pass();
        $mira->get($url)->assertOk();
        $lena->get($url)->assertOk();
        $this->guests(2, $thread, self::GENERAL);
        $this->robot($thread);

        $readers = self::readers($jonas->get($url)->assertOk());
        self::assertStringContainsString('Also reading this thread', $readers);
        self::assertStringContainsString('>Mira<', $readers);
        self::assertStringContainsString('2 guests', $readers);
        self::assertStringNotContainsString('Lena', $readers, 'members who hide their status stay hidden');

        // Nobody sees themselves; Jonas was recorded by his visit.
        $this->pass();
        $forMira = self::readers($mira->get($url)->assertOk());
        self::assertStringContainsString('>Jonas<', $forMira);
        self::assertStringNotContainsString('>Mira<', $forMira);

        // Readers of a thread are in its forum too; the forum page lists them.
        $forum = self::readers($this->follow($jonas, '/forums/' . self::GENERAL));
        self::assertStringContainsString('Also in this forum', $forum);
        self::assertStringContainsString('>Mira<', $forum);
        self::assertStringContainsString('2 guests', $forum);

        // Administrators who manage members see hidden members, as on the online page.
        self::assertStringContainsString('>Lena<', self::readers($this->adminClient()->get($url)->assertOk()));

        // Another page of the same thread within half a minute is not another write.
        $miraId = (int) $this->scalar('SELECT id FROM users WHERE username = ?', ['Mira']);
        $recorded = (int) $this->scalar('SELECT last_activity_at FROM visitor_activity WHERE visitor_key = ?', ["u:{$miraId}"]);
        $this->clock->advance(Duration::fromSeconds(5));
        $mira->get($url . '?page=1')->assertOk();
        self::assertSame($recorded, (int) $this->scalar('SELECT last_activity_at FROM visitor_activity WHERE visitor_key = ?', ["u:{$miraId}"]));

        // Somewhere else is somewhere else at once: Mira moves on to the index.
        $mira->get('/')->assertOk();
        self::assertStringNotContainsString('>Mira<', self::readers($jonas->get($url)->assertOk()));
        // And back, a few seconds later.
        $this->clock->advance(Duration::fromSeconds(5));
        $mira->get($url)->assertOk();
        self::assertStringContainsString('>Mira<', self::readers($jonas->get($url)->assertOk()));
        $mira->get('/')->assertOk();

        // Once the online window has passed, no one is shown.
        $this->clock->advance(Duration::fromMinutes(16));
        self::assertSame('', self::readers($jonas->get($url)->assertOk()));
        $jonasId = (int) $this->scalar('SELECT id FROM users WHERE username = ?', ['Jonas']);
        self::assertSame(
            ['members' => [], 'more' => 0, 'guest_count' => 0],
            $this->app()->container->get(OnlineService::class)->reading('thread', $thread, "u:{$jonasId}", true),
        );
    }

    public function testManyReadersAreSummarised(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'A crowded thread');
        $now = $this->clock->timestamp();
        for ($i = 1; $i <= 33; $i++) {
            $reader = $this->createMember("Reader {$i}");
            $this->execute(
                'INSERT INTO visitor_activity (visitor_key, user_id, ip, is_robot, route, route_params, thread_id, node_id, last_activity_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                ["u:{$reader->id}", $reader->id, '192.0.2.1', false, 'thread', '{"id":' . $thread . '}', $thread, self::GENERAL, $now - $i],
            );
        }
        $online = $this->app()->container->get(OnlineService::class);
        $readers = $online->reading('thread', $thread, '', false);
        self::assertCount(30, $readers['members']);
        self::assertSame(3, $readers['more']);
        self::assertSame('Reader 1', $readers['members'][0]->username, 'the most recent first');

        // A crowd of guests, all more recent than the members, still leaves the members listed and counted.
        for ($i = 1; $i <= 120; $i++) {
            $this->execute(
                'INSERT INTO visitor_activity (visitor_key, user_id, ip, is_robot, route, route_params, thread_id, node_id, last_activity_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                ["g:crowd{$i}", 0, '192.0.2.2', false, 'thread', '{"id":' . $thread . '}', $thread, self::GENERAL, $now],
            );
        }
        $crowd = $online->reading('thread', $thread, 'g:crowd7', false);
        self::assertCount(30, $crowd['members']);
        self::assertSame(3, $crowd['more']);
        self::assertSame(119, $crowd['guest_count'], 'the viewer is not counted');
        self::assertSame('Reader 1', $crowd['members'][0]->username);
        $this->pass();
        self::assertStringContainsString('and 3 more members', self::readers($this->follow($mira, "/threads/{$thread}")));
    }

    public function testWhoPostedCountsVisibleMessagesOfReadableThreads(): void
    {
        $this->countersMayDrift = true; // changes post states by hand
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Who posted in here');
        $jonas = $this->memberClient('Jonas');
        foreach (['One from Jonas', 'Two from Jonas', 'Three from Jonas'] as $message) {
            $this->reply($jonas, $thread, $message);
        }
        $this->reply($mira, $thread, 'Mira answers');
        $removed = $this->reply($jonas, $thread, 'Removed later');
        $this->execute("UPDATE posts SET state = 'deleted' WHERE id = ?", [$removed]);

        $threadPage = $this->follow($this->newClient(), "/threads/{$thread}");
        $threadPage->assertSee("/threads/{$thread}/posters");
        $page = $this->newClient()->get("/threads/{$thread}/posters")->assertOk();
        $page->assertSee('2 members have written in this thread');
        $page->assertSee('noindex');
        self::assertSame(1, preg_match_all('~posters-list__item~', $page->body()) - 1, 'two rows');
        self::assertMatchesRegularExpression('~>Jonas<.*?3 messages.*?>Mira<.*?2 messages~s', $page->body());

        // A thread without replies has no link; a thread the visitor cannot read has no list.
        $quiet = $this->startThread($this->memberClient('Lena'), 'Nobody answered yet');
        $this->follow($this->newClient(), "/threads/{$quiet}")->assertDontSee("/threads/{$quiet}/posters");
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Guest->value, self::GENERAL, ['forum.view_threads' => PermissionValue::Never]);
        $this->newClient()->get("/threads/{$thread}/posters")->assertStatus(404);
        $this->newClient()->get('/threads/999999/posters')->assertStatus(404);
    }

    /** @param list<mixed> $params */
    private function execute(string $sql, array $params = []): void
    {
        static::$db->execute($sql, $params);
    }

    /** The "who else is reading" box of a page, or '' when there is none. */
    private static function readers(TestResponse $response): string
    {
        return preg_match('~<section class="readers".*?</section>~s', $response->body(), $m) === 1 ? $m[0] : '';
    }

    private function follow(\Inferno\Tests\Support\TestClient $client, string $uri): TestResponse
    {
        $response = $client->get($uri);
        return $response->status() === 200 ? $response : $client->get((string) $response->location())->assertOk();
    }

    private function guests(int $count, int $threadId, int $nodeId, string $tag = 'test'): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->execute(
                'INSERT INTO visitor_activity (visitor_key, user_id, ip, is_robot, route, route_params, thread_id, node_id, last_activity_at) VALUES (?, 0, ?, ?, ?, ?, ?, ?, ?)',
                ["g:{$tag}-{$i}", '198.51.100.' . ($i + 1), false, $threadId > 0 ? 'thread' : 'home', $threadId > 0 ? '{"id":' . $threadId . '}' : '[]', $threadId, $nodeId, $this->clock->timestamp()],
            );
        }
    }

    private function robot(int $threadId = 0): void
    {
        $this->execute(
            'INSERT INTO visitor_activity (visitor_key, user_id, ip, is_robot, robot_name, route, route_params, thread_id, node_id, last_activity_at) VALUES (?, 0, ?, ?, ?, ?, ?, ?, ?, ?)',
            ['g:robot-' . $threadId, '203.0.113.9', true, 'bingbot', $threadId > 0 ? 'thread' : 'home', '[]', $threadId, $threadId > 0 ? self::GENERAL : 0, $this->clock->timestamp()],
        );
    }

    private function onlineNow(): int
    {
        $since = $this->clock->timestamp() - 15 * 60;
        return (int) $this->scalar('SELECT COUNT(*) FROM visitor_activity WHERE last_activity_at >= ? AND is_robot = ?', [$since, false]);
    }
}
