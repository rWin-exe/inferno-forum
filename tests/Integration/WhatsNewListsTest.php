<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Time\Duration;

final class WhatsNewListsTest extends ForumTestCase
{
    private const int INTRODUCTIONS = 3;

    public function testUnansweredListsOpenThreadsWithoutRepliesNewestFirst(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->startThread($mira, 'First without replies', 'Anyone out there?');
        $answered = $this->startThread($mira, 'Already answered', 'Hello, anyone?');
        $this->reply($jonas, $answered, 'Yes, here I am.');
        $locked = $this->startThread($mira, 'Locked without replies', 'Closed early');
        static::$db->execute('UPDATE threads SET is_locked = 1 WHERE id = ?', [$locked]);
        $this->startThread($jonas, 'Introducing myself', 'Hello to all of you', self::INTRODUCTIONS);
        $second = $this->startThread($mira, 'Second without replies', 'Still waiting here');

        $page = $this->newClient()->get('/whats-new?tab=unanswered')->assertOk();
        $page->assertSee('href="/whats-new?tab=unanswered" aria-current="page"');
        foreach (['Second without replies', 'First without replies', 'Introducing myself'] as $title) {
            $page->assertSee($title);
        }
        $page->assertDontSee('Already answered');
        $page->assertDontSee('Locked without replies');
        self::assertLessThan(strpos($page->body(), 'First without replies'), strpos($page->body(), 'Second without replies'), 'newest first');

        // Forums the visitor may not read, or ignores, are left out.
        $this->hideFromGuests(self::INTRODUCTIONS);
        $this->newClient()->get('/whats-new?tab=unanswered')->assertOk()->assertDontSee('Introducing myself');
        $mira->post('/forums/' . self::INTRODUCTIONS . '/ignore', ['ignore' => '1'])->assertRedirect();
        $mira->get('/whats-new?tab=unanswered')->assertOk()->assertDontSee('Introducing myself')->assertSee('Second without replies');
        $jonas->get('/whats-new?tab=unanswered')->assertOk()->assertSee('Introducing myself');

        // A reply takes a thread off the list.
        $this->reply($jonas, $second, 'Here you go.');
        $mira->get('/whats-new?tab=unanswered')->assertOk()->assertDontSee('Second without replies')->assertSee('First without replies');
    }

    public function testPopularRanksTheRepliesAndReactionsOfThePeriod(): void
    {
        $this->countersMayDrift = true; // back-dates and deletes posts by hand
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $lena = $this->memberClient('Lena');

        // Busy a fortnight ago: four replies.
        $old = $this->startThread($jonas, 'Busy a fortnight ago', 'This was long ago');
        foreach ([$mira, $lena, $mira, $lena] as $i => $client) {
            $this->reply($client, $old, "Old reply number {$i}");
        }
        // Moved a fortnight back (moving the clock instead would end the sessions).
        $fortnight = 14 * 86_400;
        static::$db->execute('UPDATE posts SET created_at = created_at - ? WHERE thread_id = ?', [$fortnight, $old]);
        static::$db->execute('UPDATE threads SET created_at = created_at - ?, last_post_at = last_post_at - ? WHERE id = ?', [$fortnight, $fortnight, $old]);

        // Three replies: 6 points.
        $busy = $this->startThread($mira, 'Busy this week', 'Lots to talk about');
        foreach ([$jonas, $lena, $jonas] as $i => $client) {
            $this->reply($client, $busy, "Busy reply number {$i}");
        }
        // One reply and three reactions: 5 points.
        $liked = $this->startThread($mira, 'Liked this week', 'A nice picture of the lake');
        $reply = $this->reply($jonas, $liked, 'Agreed, lovely.');
        $opener = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$liked]);
        $jonas->postJson("/posts/{$opener}/react", ['reaction_id' => 1])->assertOk();
        $lena->postJson("/posts/{$opener}/react", ['reaction_id' => 1])->assertOk();
        $lena->postJson("/posts/{$reply}/react", ['reaction_id' => 1])->assertOk();
        // A reply that was deleted does not count; nor does a thread nobody answered.
        $this->startThread($lena, 'Quiet this week', 'Nobody came by');
        $hidden = $this->startThread($lena, 'Hidden reply only', 'Shh');
        $removed = $this->reply($jonas, $hidden, 'This reply goes away');
        static::$db->execute("UPDATE posts SET state = 'deleted' WHERE id = ?", [$removed]);

        $week = $this->newClient()->get('/whats-new?tab=popular')->assertOk();
        $body = $week->body();
        self::assertNotFalse(strpos($body, 'Liked this week'));
        self::assertLessThan(strpos($body, 'Liked this week'), strpos($body, 'Busy this week'), 'six points before five');
        $week->assertSee('3 replies, 0 reactions');
        $week->assertSee('1 reply, 3 reactions');
        foreach (['Busy a fortnight ago', 'Quiet this week', 'Hidden reply only'] as $title) {
            $week->assertDontSee($title);
        }
        $week->assertSee('aria-current="true">Last 7 days');

        $month = $this->newClient()->get('/whats-new?tab=popular&period=month')->assertOk();
        self::assertLessThan(strpos($month->body(), 'Busy this week'), strpos($month->body(), 'Busy a fortnight ago'), 'eight points first');
        $month->assertSee('aria-current="true">Last 30 days');
        // An unknown period is a week.
        $this->newClient()->get('/whats-new?tab=popular&period=year')->assertOk()->assertDontSee('Busy a fortnight ago');

        // Ignored forums are left out; the ranking itself is kept for a quarter of an hour.
        $mira->post('/forums/' . self::GENERAL . '/ignore', ['ignore' => '1'])->assertRedirect();
        $mira->get('/whats-new?tab=popular')->assertOk()->assertDontSee('Busy this week')->assertSee('No replies or reactions in this time yet.');
        $this->reply($lena, $busy, 'One more, but the list is kept');
        $jonas->get('/whats-new?tab=popular')->assertOk()->assertSee('3 replies, 0 reactions');
        $this->clock->advance(Duration::fromSeconds(16 * 60));
        $jonas->get('/whats-new?tab=popular')->assertOk()->assertSee('4 replies, 0 reactions');
    }

    private function hideFromGuests(int $nodeId): void
    {
        static::$db->upsert('permission_entries', ['group_id' => 1, 'node_id' => $nodeId, 'permission' => 'forum.view', 'value' => 3], ['group_id', 'node_id', 'permission']);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
    }
}
