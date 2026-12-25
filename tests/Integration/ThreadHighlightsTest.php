<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;

/**
 * Highlights of long threads: the replies readers valued most, below the
 * opening post on the first page; never the solution, hidden replies or
 * members the reader ignores, and fresh as soon as a reaction changes.
 */
final class ThreadHighlightsTest extends ForumTestCase
{
    public function testLongThreadsShowTheRepliesReadersValuedMost(): void
    {
        $this->countersMayDrift = true; // deletes a post by hand
        $this->app()->container->get(Settings::class)->save(['posts_per_page' => 10]);
        static::$db->update('nodes', ['forum_mode' => 'questions'], ['id' => self::QUESTIONS]);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $kim = $this->memberClient('Kim');
        $thread = $this->startThread($mira, 'Best hiking trails', 'Which trail should I try first?', node: self::QUESTIONS);
        $replies = [];
        for ($i = 1; $i <= 14; $i++) {
            $replies[$i] = $this->reply($i % 2 === 0 ? $kim : $jonas, $thread, "Trail number {$i} is lovely.");
        }
        // How readers valued them: Kim wrote the even ones.
        foreach ([3 => 3, 4 => 5, 9 => 4, 11 => 2, 12 => 2, 13 => 3] as $reply => $votes) {
            static::$db->update('posts', ['vote_count' => $votes], ['id' => $replies[$reply]]);
        }

        self::assertSame([], $this->highlights($mira, $thread), 'Fourteen replies are read in full anyway.');
        $replies[15] = $this->reply($jonas, $thread, 'Trail number 15 is lovely.');
        self::assertSame([4, 9, 3], $this->highlights($mira, $thread));
        $guest = $this->newClient();
        self::assertSame([4, 9, 3], $this->highlights($guest, $thread));

        $page = $mira->follow($mira->get("/threads/{$thread}"))->body();
        $box = strpos($page, 'class="card highlights"');
        self::assertGreaterThan(strpos($page, 'id="post-' . $this->thread($thread)['first_post_id'] . '"'), $box);
        self::assertLessThan(strpos($page, 'id="post-' . $replies[1] . '"'), $box, 'Right below the opening post.');
        self::assertStringContainsString('<span class="visually-hidden">Helpful votes:</span> 5', $page);

        // Only on the first page, and not when the most helpful replies come first anyway.
        self::assertStringNotContainsString('class="card highlights"', $mira->follow($mira->get("/threads/{$thread}?page=2"))->body());
        self::assertStringNotContainsString('class="card highlights"', $mira->follow($mira->get("/threads/{$thread}?order=helpful"))->body());

        // The solution has its own box; hidden replies and ignored members never show.
        $mira->postJson("/posts/{$replies[4]}/solution", ['mark' => '1'])->assertOk();
        self::assertSame([9, 3, 13], $this->highlights($mira, $thread));
        static::$db->update('posts', ['state' => 'deleted'], ['id' => $replies[9]]);
        self::assertSame([3, 13], $this->highlights($mira, $thread));
        $mira->post('/members/' . $this->userId('Kim') . '/ignore')->assertRedirect();
        static::$db->update('posts', ['vote_count' => 6], ['id' => $replies[12]]);
        $mira->postJson("/posts/{$replies[12]}/react", ['reaction_id' => 1])->assertOk();
        self::assertSame([3, 13], $this->highlights($mira, $thread), 'Kim is ignored.');
        self::assertSame([12, 3, 13], $this->highlights($guest, $thread));

        // A reaction brings a reply in at once, without waiting for the cache.
        $this->memberClient('Lea')->postJson("/posts/{$replies[11]}/react", ['reaction_id' => 1])->assertOk();
        self::assertSame([3, 11, 13], $this->highlights($mira, $thread));
    }

    /**
     * The highlighted replies on the thread's first page, by their number in the thread.
     *
     * @return list<int>
     */
    private function highlights(TestClient $client, int $thread): array
    {
        $page = $client->follow($client->get("/threads/{$thread}"))->assertOk()->body();
        if (preg_match('~<section class="card highlights".*?</section>~s', $page, $section) !== 1) {
            return [];
        }
        preg_match_all('~Trail number (\d+) is lovely~', $section[0], $m);
        return array_map(intval(...), $m[1]);
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
