<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Discovery\IndexNow;
use Inferno\Permission\PermissionService;
use Inferno\Settings\Settings;
use Inferno\System\SystemState;
use Inferno\Tests\Support\TestClient;
use RuntimeException;
use Time\Duration;

final class IndexNowTest extends ForumTestCase
{
    private const int OFF_TOPIC = 7;

    public function testNothingIsSentOrServedUntilAnAdministratorSwitchesItOn(): void
    {
        $mira = $this->memberClient('Mira');
        $this->startThread($mira, 'Kittens in the garden');
        $this->later(600);

        self::assertSame(0, $this->runIndexNow());
        self::assertSame([], $this->indexNow->requests);
        self::assertNull($this->scalar("SELECT value FROM system_state WHERE name = 'indexnow.key'"));
        $this->client->get('/' . str_repeat('a', 32) . '.txt')->assertStatus(404);
        $this->adminClient()->get('/admin/system')->assertOk()->assertSee('Off (Settings, Search engines)');
    }

    public function testNewAndChangedPublicThreadsAreSentWithTheBoardsKey(): void
    {
        $mira = $this->memberClient('Mira');
        $before = $this->startThread($mira, 'Written before it was switched on');
        $this->switchOn();

        // Half a minute later (startThread waits out the flood interval)…
        $kittens = $this->startThread($mira, 'Kittens in the garden');
        self::assertSame(0, $this->runIndexNow(), 'guests still get the cached page for a minute');
        self::assertSame([], $this->indexNow->requests);

        $this->later(60);
        self::assertSame(1, $this->runIndexNow());
        $request = $this->indexNow->requests[0];
        self::assertSame(IndexNow::ENDPOINT, $request['url']);
        $key = (string) $request['body']['key'];
        self::assertMatchesRegularExpression('~^[0-9a-f]{32}$~', $key);
        self::assertSame('localhost', $request['body']['host']);
        self::assertSame("http://localhost/{$key}.txt", $request['body']['keyLocation']);
        self::assertSame(["http://localhost/threads/{$kittens}/kittens-in-the-garden"], $request['body']['urlList'], 'not the thread from before');

        // The key file proves the addresses come from this board.
        $file = $this->client->get("/{$key}.txt")->assertOk();
        self::assertSame($key, $file->body());
        self::assertStringStartsWith('text/plain', (string) $file->header('Content-Type'));
        $this->client->get('/' . str_repeat('0', 32) . '.txt')->assertStatus(404);
        $this->client->get('/robots.txt')->assertOk()->assertSee('Sitemap:');

        // Nothing changed: nothing sent.
        $this->later(300);
        self::assertSame(0, $this->runIndexNow());
        self::assertCount(1, $this->indexNow->requests);

        // An edit (with a new title) and a reply are changes too.
        $first = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$before]);
        $mira->postJson("/posts/{$first}/edit", ['message' => 'Now with a better title', 'title' => 'Written before, edited after'])->assertOk();
        $this->reply($mira, $kittens, 'And a reply about the kittens');
        $this->later(90);
        self::assertSame(2, $this->runIndexNow());
        $this->assertSent([
            "http://localhost/threads/{$before}/written-before-edited-after",
            "http://localhost/threads/{$kittens}/kittens-in-the-garden",
        ]);
        self::assertSame($key, $this->indexNow->requests[1]['body']['key'], 'the key stays');

        $this->adminClient()->get('/admin/system')->assertOk()->assertSee('Last sent')->assertSee('2 addresses');
    }

    public function testOnlyThreadsGuestsCanReadAreSent(): void
    {
        $this->countersMayDrift = true; // sets reply counts and states by hand
        $this->switchOn();
        $mira = $this->memberClient('Mira');
        $this->hideFromGuests(self::OFF_TOPIC);
        $this->startThread($mira, 'Members only', 'Not for search engines', self::OFF_TOPIC);
        $waiting = $this->startThread($mira, 'Awaiting approval');
        static::$db->update('threads', ['state' => 'moderated'], ['id' => $waiting]);
        $long = $this->startThread($mira, 'A long thread');
        // Replies go to the last page, so that page is sent as well.
        static::$db->update('threads', ['reply_count' => 25], ['id' => $long]);
        $this->later(90);

        self::assertSame(2, $this->runIndexNow());
        self::assertSame([
            "http://localhost/threads/{$long}/a-long-thread",
            "http://localhost/threads/{$long}/a-long-thread?page=2",
        ], $this->indexNow->lastUrls());

        // A thread that was never public is not sent when it is deleted.
        $this->adminClient()->post("/threads/{$waiting}/moderate", ['action' => 'delete', 'hard' => '1'])->assertRedirect();
        $this->later(90);
        self::assertSame(0, $this->runIndexNow());
        self::assertCount(1, $this->indexNow->requests);
    }

    public function testThreadsThatLeavePublicViewAreSentSoThatSearchEnginesDropThem(): void
    {
        $mira = $this->memberClient('Mira');
        $deleted = $this->startThread($mira, 'Deleted by a moderator');
        $purged = $this->startThread($mira, 'Purged spam');
        $moved = $this->startThread($mira, 'Moved out of sight');
        $restored = $this->startThread($mira, 'Deleted and restored');
        $this->hideFromGuests(self::OFF_TOPIC);
        $this->switchOn();

        $admin = $this->adminClient();
        $admin->post("/threads/{$deleted}/moderate", ['action' => 'delete', 'reason' => 'Off topic'])->assertRedirect();
        $admin->post("/threads/{$purged}/moderate", ['action' => 'delete', 'hard' => '1'])->assertRedirect();
        $admin->post("/threads/{$moved}/moderate", ['action' => 'move', 'node_id' => self::OFF_TOPIC])->assertRedirect();
        $admin->post("/threads/{$restored}/moderate", ['action' => 'delete'])->assertRedirect();
        $admin->post("/threads/{$restored}/moderate", ['action' => 'restore'])->assertRedirect();
        self::assertNull($this->scalar('SELECT id FROM threads WHERE id = ?', [$purged]));
        $this->later(90);

        self::assertSame(4, $this->runIndexNow());
        $this->assertSent([
            "http://localhost/threads/{$deleted}/deleted-by-a-moderator",
            "http://localhost/threads/{$purged}/purged-spam",
            "http://localhost/threads/{$moved}/moved-out-of-sight",
            "http://localhost/threads/{$restored}/deleted-and-restored",
        ]);
        foreach (["/threads/{$deleted}", "/threads/{$purged}", "/threads/{$moved}"] as $gone) {
            $this->client->get($gone)->assertStatus(404);
        }

        // Out of sight, its changes are nobody else's business.
        $first = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$moved]);
        $mira->postJson("/posts/{$first}/edit", ['message' => 'Edited where guests cannot look'])->assertOk();
        $this->later(90);
        self::assertSame(0, $this->runIndexNow());
        self::assertCount(1, $this->indexNow->requests);
    }

    public function testFailedSubmissionsAreTriedAgainAndRefusalsShowOnTheSystemPage(): void
    {
        $this->switchOn();
        $mira = $this->memberClient('Mira');
        $admin = $this->adminClient();
        $first = $this->startThread($mira, 'First thread');
        $this->later(90);

        // Busy: kept for the next run.
        $this->indexNow->answer(429);
        self::assertSame(0, $this->runIndexNow());
        $admin->get('/admin/system')->assertOk()->assertSee('Service busy')->assertSee('HTTP 429');

        // Unreachable: kept as well, and sent together with what changed meanwhile.
        $second = $this->startThread($mira, 'Second thread');
        $this->later(90);
        $this->indexNow->answer(new RuntimeException('Connection refused'));
        self::assertSame(0, $this->runIndexNow());
        $admin->get('/admin/system')->assertOk()->assertSee('Service unreachable');

        $this->later(300);
        self::assertSame(2, $this->runIndexNow());
        $this->assertSent(["http://localhost/threads/{$first}/first-thread", "http://localhost/threads/{$second}/second-thread"]);
        self::assertCount(3, $this->indexNow->requests);

        // Refused: not sent again (it would be refused again), and the system page says why.
        $third = $this->startThread($mira, 'Third thread');
        $this->later(90);
        $this->indexNow->answer(403);
        self::assertSame(0, $this->runIndexNow());
        $admin->get('/admin/system')->assertOk()->assertSee('Refused')->assertSee('HTTP 403, 1 address')->assertSee('could not confirm the key');
        $this->later(300);
        self::assertSame(0, $this->runIndexNow());
        self::assertCount(4, $this->indexNow->requests);
        self::assertSame(["http://localhost/threads/{$third}/third-thread"], $this->indexNow->requests[3]['body']['urlList']);
    }

    public function testItCatchesUpOnOneDayAtMostAndWaitsWhileTheBoardIsClosed(): void
    {
        $this->countersMayDrift = true; // back-dates a thread by hand
        $this->switchOn();
        $mira = $this->memberClient('Mira');
        $old = $this->startThread($mira, 'Two days old');
        static::$db->update('threads', ['last_post_at' => $this->clock->timestamp() - 2 * 86_400], ['id' => $old]);
        $recent = $this->startThread($mira, 'From today');
        $this->state()->set(IndexNow::COVERED_UNTIL, (string) ($this->clock->timestamp() - 3 * 86_400));
        $this->later(90);
        self::assertSame(1, $this->runIndexNow());
        self::assertSame(["http://localhost/threads/{$recent}/from-today"], $this->indexNow->lastUrls());

        $settings = $this->app()->container->get(Settings::class);
        $settings->save(['board_closed' => true]);
        $closed = $this->startThread($this->adminClient(), 'Written while closed');
        $this->later(90);
        self::assertSame(0, $this->runIndexNow());
        self::assertCount(1, $this->indexNow->requests);
        $settings->save(['board_closed' => false]);
        $this->later(60);
        self::assertSame(1, $this->runIndexNow());
        self::assertSame(["http://localhost/threads/{$closed}/written-while-closed"], $this->indexNow->lastUrls());
    }

    public function testSwitchedOffAndOnAgainItStartsFromThatMomentAndRunsWithTheBackgroundTasks(): void
    {
        $this->switchOn();
        $mira = $this->memberClient('Mira');
        $this->app()->container->get(Settings::class)->save(['indexnow' => false]);
        self::assertSame(0, $this->runIndexNow());
        self::assertNull($this->state()->get(IndexNow::COVERED_UNTIL));
        $this->startThread($mira, 'Written while it was off');
        $this->later(90);
        self::assertSame(0, $this->runIndexNow());

        $this->switchOn();
        $new = $this->startThread($mira, 'Written after it was on again');
        $this->later(90);
        $admin = $this->adminClient();
        $admin->post('/admin/system/tasks', ['task' => 'indexnow'])->assertRedirect('/admin/system#tasks');
        self::assertSame(["http://localhost/threads/{$new}/written-after-it-was-on-again"], $this->indexNow->lastUrls());
        $admin->get('/admin/system')->assertOk()->assertSee('Changed public threads for search engines');
    }

    /**
     * The addresses of the last submission, in any order.
     *
     * @param list<string> $expected
     */
    private function assertSent(array $expected): void
    {
        $urls = $this->indexNow->lastUrls();
        sort($expected);
        sort($urls);
        self::assertSame($expected, $urls);
    }

    private function switchOn(): void
    {
        $this->app()->container->get(Settings::class)->save(['indexnow' => true]);
        // The first run only notes when it started.
        self::assertSame(0, $this->runIndexNow());
    }

    private function runIndexNow(): int
    {
        return $this->app()->container->get(IndexNow::class)->run();
    }

    private function later(int $seconds): void
    {
        $this->clock->advance(Duration::fromSeconds($seconds));
    }

    private function state(): SystemState
    {
        return $this->app()->container->get(SystemState::class);
    }

    private function hideFromGuests(int $nodeId): void
    {
        static::$db->upsert('permission_entries', ['group_id' => 1, 'node_id' => $nodeId, 'permission' => 'forum.view', 'value' => 3], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
    }
}
