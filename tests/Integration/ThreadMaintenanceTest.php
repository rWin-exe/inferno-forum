<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Admin\Maintenance;
use Inferno\Forum\ThreadMaintenance;

/**
 * The set-based rebuild against a straightforward reference: visible posts
 * numbered in the order they were written, hidden posts on the position of
 * the next visible one, counters from the first and the last visible post.
 */
final class ThreadMaintenanceTest extends ForumTestCase
{
    /** These tests break counters on purpose, to see them rebuilt. */
    protected bool $countersMayDrift = true;

    private const array STATES = ['visible', 'visible', 'visible', 'moderated', 'deleted'];

    public function testRebuildMatchesTheReferenceForMixedThreads(): void
    {
        $threads = $this->createThreads(40, seed: 7);
        // Ids with a gap, so ranges do not line up with counts.
        static::$db->delete('posts', ['thread_id' => $threads[5]]);
        static::$db->delete('threads', ['id' => $threads[5]]);
        array_splice($threads, 5, 1);

        $expected = $this->reference($threads);
        $all = (int) static::$db->scalar('SELECT COUNT(*) FROM threads');
        self::assertSame($all, $this->app()->container->get(Maintenance::class)->rebuildThreads());

        self::assertSame($expected['posts'], $this->positions($threads));
        self::assertSame($expected['threads'], $this->counters($threads));
    }

    public function testSingleThreadRebuildLeavesOtherThreadsAlone(): void
    {
        $threads = $this->createThreads(6, seed: 11);
        $target = $threads[2];
        $before = ['posts' => $this->positions($threads), 'threads' => $this->counters($threads)];
        $expected = $this->reference([$target]);

        $maintenance = $this->app()->container->get(ThreadMaintenance::class);
        $maintenance->rebuildPositions($target);
        $maintenance->rebuildCounters($target);

        $after = ['posts' => $this->positions($threads), 'threads' => $this->counters($threads)];
        foreach ($threads as $id) {
            if ($id === $target) {
                self::assertSame($expected['posts'][$id], $after['posts'][$id]);
                self::assertSame($expected['threads'][$id], $after['threads'][$id]);
            } else {
                self::assertSame($before['posts'][$id], $after['posts'][$id], "Thread {$id}");
                self::assertSame($before['threads'][$id], $after['threads'][$id], "Thread {$id}");
            }
        }
    }

    public function testThreadWithoutVisiblePostsKeepsItsCounters(): void
    {
        $id = $this->insertThread([['deleted', 100], ['moderated', 200]]);
        $stored = $this->counters([$id])[$id];

        self::assertFalse($this->app()->container->get(ThreadMaintenance::class)->rebuildCounters($id));
        self::assertSame($stored, $this->counters([$id])[$id]);
    }

    public function testTiesInTimeFollowThePostId(): void
    {
        $id = $this->insertThread([['visible', 500], ['moderated', 500], ['visible', 500], ['visible', 400]]);
        $posts = array_map(intval(...), static::$db->column('SELECT id FROM posts WHERE thread_id = ? ORDER BY id', [$id]));

        $this->app()->container->get(Maintenance::class)->rebuildThreads();

        // Written last but dated first, the fourth post opens the thread.
        self::assertSame([$posts[0] => 1, $posts[1] => 2, $posts[2] => 2, $posts[3] => 0], $this->positions([$id])[$id]);
        $thread = $this->thread($id);
        self::assertSame([2, $posts[3], $posts[2]], [(int) $thread['reply_count'], (int) $thread['first_post_id'], (int) $thread['last_post_id']]);
    }

    /**
     * @return list<int> thread ids
     */
    private function createThreads(int $count, int $seed): array
    {
        mt_srand($seed);
        $threads = [];
        for ($i = 0; $i < $count; $i++) {
            $posts = [];
            for ($p = 0, $n = mt_rand(1, 9); $p < $n; $p++) {
                // Few distinct times, so many posts share one.
                $posts[] = [self::STATES[mt_rand(0, count(self::STATES) - 1)], 1_000 + mt_rand(0, 6) * 60];
            }
            $threads[] = $this->insertThread($posts);
        }
        mt_srand();
        return $threads;
    }

    /**
     * Posts get stale positions and the thread stale counters, as after an import.
     *
     * @param list<array{string, int}> $posts state and time of each post
     */
    private function insertThread(array $posts): int
    {
        $thread = (int) static::$db->insert('threads', [
            'node_id' => self::GENERAL, 'user_id' => 1, 'username' => 'Admin', 'title' => 'Rebuild', 'created_at' => 1_000,
            'reply_count' => 99, 'first_post_id' => 0, 'last_post_id' => 0, 'last_post_at' => 0,
            'last_post_user_id' => 0, 'last_post_username' => 'Stale', 'is_sticky' => false, 'is_locked' => false,
        ]);
        foreach ($posts as $i => [$state, $time]) {
            static::$db->insert('posts', [
                'thread_id' => $thread, 'user_id' => 1 + $i % 2, 'username' => 'Writer ' . $i, 'created_at' => $time,
                'position' => 7, 'state' => $state, 'message' => 'Post ' . $i,
            ]);
        }
        return $thread;
    }

    /**
     * @param list<int> $threads
     * @return array{posts: array<int, array<int, int>>, threads: array<int, array<string, int|string>>}
     */
    private function reference(array $threads): array
    {
        $expected = ['posts' => [], 'threads' => $this->counters($threads)];
        foreach ($threads as $id) {
            $rows = static::$db->select('SELECT id, state, user_id, username, created_at FROM posts WHERE thread_id = ?', [$id]);
            usort($rows, static fn (array $a, array $b): int => [(int) $a['created_at'], (int) $a['id']] <=> [(int) $b['created_at'], (int) $b['id']]);
            $visible = [];
            $next = 0;
            foreach ($rows as $row) {
                $expected['posts'][$id][(int) $row['id']] = $next;
                if ($row['state'] === 'visible') {
                    $next++;
                    $visible[] = $row;
                }
            }
            ksort($expected['posts'][$id]);
            if ($visible !== []) {
                $last = $visible[count($visible) - 1];
                $expected['threads'][$id] = [
                    'reply_count' => count($visible) - 1,
                    'first_post_id' => (int) $visible[0]['id'],
                    'last_post_id' => (int) $last['id'],
                    'last_post_at' => (int) $last['created_at'],
                    'last_post_user_id' => (int) $last['user_id'],
                    'last_post_username' => (string) $last['username'],
                ];
            }
        }
        return $expected;
    }

    /**
     * @param list<int> $threads
     * @return array<int, array<int, int>> post positions per thread
     */
    private function positions(array $threads): array
    {
        $positions = [];
        foreach ($threads as $id) {
            $positions[$id] = [];
            foreach (static::$db->select('SELECT id, position FROM posts WHERE thread_id = ? ORDER BY id', [$id]) as $row) {
                $positions[$id][(int) $row['id']] = (int) $row['position'];
            }
        }
        return $positions;
    }

    /**
     * @param list<int> $threads
     * @return array<int, array<string, int|string>>
     */
    private function counters(array $threads): array
    {
        $counters = [];
        foreach ($threads as $id) {
            $thread = $this->thread($id);
            $counters[$id] = [
                'reply_count' => (int) $thread['reply_count'],
                'first_post_id' => (int) $thread['first_post_id'],
                'last_post_id' => (int) $thread['last_post_id'],
                'last_post_at' => (int) $thread['last_post_at'],
                'last_post_user_id' => (int) $thread['last_post_user_id'],
                'last_post_username' => (string) $thread['last_post_username'],
            ];
        }
        return $counters;
    }
}
