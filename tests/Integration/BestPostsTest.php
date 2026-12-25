<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\User\SystemGroup;

final class BestPostsTest extends ForumTestCase
{
    private const int INTRODUCTIONS = 3;

    public function testPostsAreRankedByReactionsAndHelpfulVotes(): void
    {
        $this->countersMayDrift = true; // sets how posts were valued by hand
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Lakes worth a visit', 'Which lakes do you like?');
        $first = $this->reply($mira, $thread, 'The one behind the hill.');
        $second = $this->reply($mira, $thread, 'The deep blue one.');
        $third = $this->reply($mira, $thread, 'A puddle, really.');
        $this->valued($first, 3);
        $this->valued($second, 2, 4);
        $this->valued($third, -2, 1);

        $page = $this->newClient()->get('/whats-new/best')->assertOk();
        $page->assertSee('href="/whats-new/best" aria-current="page"');
        self::assertSame([$second, $first], $this->listed($page->body()), 'the sum counts, and what adds up to nothing is left out');
        $page->assertSee('The deep blue one.');
        $page->assertSee('Lakes worth a visit');
    }

    public function testAPeriodHoldsThePostsWrittenInIt(): void
    {
        $this->countersMayDrift = true;
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Years of posts', 'A thread that spans years');
        $posts = [];
        foreach (['week' => '-2 days', 'month' => '-20 days', 'year' => '-200 days', 'old' => '-3 years'] as $name => $when) {
            $posts[$name] = $this->reply($mira, $thread, "Written {$when}");
            $this->valued($posts[$name], count($posts));
            static::$db->update('posts', ['created_at' => $this->clock->now()->modify($when)->getTimestamp()], ['id' => $posts[$name]]);
        }

        $guest = $this->newClient();
        self::assertSame([$posts['week']], $this->listed($guest->get('/whats-new/best?period=week')->body()));
        self::assertSame([$posts['month'], $posts['week']], $this->listed($guest->get('/whats-new/best')->body()));
        self::assertSame([$posts['year'], $posts['month'], $posts['week']], $this->listed($guest->get('/whats-new/best?period=year')->body()));
        self::assertSame([$posts['old'], $posts['year'], $posts['month'], $posts['week']], $this->listed($guest->get('/whats-new/best?period=ever')->body()));

        // One calendar year, offered back to the board's first.
        $year = $this->clock->now()->modify('-3 years')->format('Y');
        $page = $guest->get('/whats-new/best?period=' . $year)->assertOk();
        self::assertSame([$posts['old']], $this->listed($page->body()));
        $page->assertSee("period={$year}\"");
        $page->assertDontSee('period=' . ((int) $year - 1) . '"');
        // What is no period of the board shows the usual one.
        $page = $guest->get('/whats-new/best?period=1066')->assertOk();
        self::assertSame([$posts['month'], $posts['week']], $this->listed($page->body()));
    }

    public function testNobodySeesWhatTheyMayNotRead(): void
    {
        $this->countersMayDrift = true;
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $open = $this->opener($this->startThread($mira, 'Open to all', 'Everybody may read this'));
        $closed = $this->opener($this->startThread($mira, 'Members only', 'Not for guests', self::INTRODUCTIONS));
        $sunk = $this->opener($this->startThread($mira, 'Sunk by the team', 'No list names this'));
        $hidden = $this->opener($this->startThread($mira, 'Taken away', 'Deleted by the team'));
        $byJonas = $this->opener($this->startThread($jonas, 'Written by Jonas', 'Hello from Jonas'));
        foreach ([$open => 1, $closed => 2, $sunk => 3, $hidden => 4, $byJonas => 5] as $post => $value) {
            $this->valued($post, $value);
        }
        static::$db->execute('UPDATE threads SET is_sunk = 1 WHERE first_post_id = ?', [$sunk]);
        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Guest->value, self::INTRODUCTIONS, [
            Permission::ViewNode->value => PermissionValue::Deny,
        ]);

        self::assertSame([$byJonas, $hidden, $open], $this->listed($this->newClient()->get('/whats-new/best')->body()));
        self::assertSame([$byJonas, $hidden, $closed, $open], $this->listed($mira->get('/whats-new/best')->body()));

        // The ranking is kept for a while; what is taken away meanwhile is gone at once.
        $this->adminClient()->post('/threads/' . $this->row('SELECT thread_id FROM posts WHERE id = ?', [$hidden])['thread_id'] . '/moderate', ['action' => 'delete'])->assertRedirect();
        self::assertSame([$byJonas, $closed, $open], $this->listed($mira->get('/whats-new/best')->body()));

        // Ignored members and forums.
        $jonasId = (int) $this->scalar("SELECT id FROM users WHERE username = 'Jonas'");
        $mira->post("/members/{$jonasId}/ignore", ['ignore' => '1'])->assertRedirect();
        $mira->post('/forums/' . self::INTRODUCTIONS . '/ignore', ['ignore' => '1'])->assertRedirect();
        self::assertSame([$open], $this->listed($mira->get('/whats-new/best')->body()));
    }

    public function testLongListsHavePages(): void
    {
        $this->countersMayDrift = true;
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'A long one', 'With many replies');
        $post = static::$db->first('SELECT * FROM posts WHERE thread_id = ?', [$thread]) ?? [];
        unset($post['id']);
        for ($i = 1; $i <= 21; $i++) {
            static::$db->insert('posts', [...$post, 'position' => $i, 'reaction_score' => $i]);
        }

        $guest = $this->newClient();
        $first = $guest->get('/whats-new/best')->assertOk();
        self::assertCount(20, $this->listed($first->body()));
        $first->assertSee('href="/whats-new/best?page=2"');
        $second = $guest->get('/whats-new/best?page=2')->assertOk();
        self::assertCount(1, $this->listed($second->body()));
        $second->assertSee('start="21"');
        $second->assertDontSee('page=3');
    }

    public function testAnEmptyBoardSaysSo(): void
    {
        $page = $this->newClient()->get('/whats-new/best', ['Accept-Language' => 'de'])->assertOk();
        $page->assertSee('Kein Beitrag aus diesem Zeitraum');
        $page->assertDontSee('period=' . $this->clock->now()->format('Y'));
    }

    private function valued(int $postId, int $reactions, int $votes = 0): void
    {
        static::$db->update('posts', ['reaction_score' => $reactions, 'vote_count' => $votes], ['id' => $postId]);
    }

    private function opener(int $threadId): int
    {
        return (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$threadId]);
    }

    /** @return list<int> ids of the posts on the page, in its order */
    private function listed(string $body): array
    {
        preg_match_all('~class="result__title" href="/posts/(\d+)"~', $body, $matches);
        return array_map(intval(...), $matches[1]);
    }
}
