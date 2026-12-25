<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Admin\Maintenance;
use Inferno\Tests\Support\TestClient;
use Time\Duration;

abstract class ForumTestCase extends IntegrationTestCase
{
    protected const int GENERAL = 5; // "General Discussion" from the default install
    protected const int ANNOUNCEMENTS = 2;
    protected const int QUESTIONS = 9; // "Questions & Help", where every thread is a question
    protected const int SUGGESTIONS = 10; // "Feedback & Ideas", where every thread is a suggestion

    /** Set by a test that changes counters by hand on purpose (to test what reads them). */
    protected bool $countersMayDrift = false;

    /**
     * After every passing test, the counters the board keeps as it goes (replies,
     * positions, votes, forum totals and latest posts, members' messages,
     * solutions, reaction scores, trophy points) must equal what recounting from scratch gives.
     */
    #[\Override]
    protected function tearDown(): void
    {
        try {
            // Classes that keep their data between tests restart the clock for each, so "latest" is not comparable there.
            if (static::$transactional && !$this->countersMayDrift && $this->status()->isSuccess()) {
                $this->assertNoCounterDrift();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function assertNoCounterDrift(): void
    {
        $snapshot = static fn (): array => [
            'thread' => static::$db->select('SELECT id, reply_count, first_post_id, last_post_id, last_post_at, last_post_user_id, bumped_at, vote_count FROM threads ORDER BY id'),
            'post position' => static::$db->select('SELECT id, position FROM posts ORDER BY id'),
            'forum' => static::$db->select("SELECT id, thread_count, post_count, last_post_id, last_post_at, last_thread_id FROM nodes WHERE node_type = 'forum' ORDER BY id"),
            'member' => static::$db->select('SELECT id, message_count, thread_count, solution_count, reaction_score, trophy_points FROM users ORDER BY id'),
        ];
        $before = $snapshot();
        $maintenance = $this->app()->container->get(Maintenance::class);
        $maintenance->rebuildThreads();
        $maintenance->rebuildForums();
        $maintenance->rebuildMembers();
        $after = $snapshot();

        $drift = [];
        foreach ($before as $kind => $rows) {
            $recounted = array_column($after[$kind], null, 'id');
            foreach ($rows as $row) {
                $fresh = $recounted[$row['id']] ?? [];
                foreach ($row as $column => $value) {
                    if ($column !== 'id' && (string) $value !== (string) ($fresh[$column] ?? '')) {
                        $drift[] = "{$kind} {$row['id']}: {$column} is {$value}, recounting gives " . ($fresh[$column] ?? 'nothing');
                    }
                }
            }
        }
        self::assertSame([], $drift, 'Counters drifted from what recounting gives');
    }

    protected function memberClient(string $name): TestClient
    {
        $this->createMember($name, 'Member-pass-' . strlen($name) . '-x');
        $client = $this->newClient();
        $client->login($name, 'Member-pass-' . strlen($name) . '-x')->assertRedirect('/');
        return $client;
    }

    protected function adminClient(): TestClient
    {
        $client = $this->newClient();
        $client->login('Admin', self::ADMIN_PASSWORD)->assertRedirect('/');
        return $client;
    }

    /** Creates a thread and returns its id. */
    protected function startThread(TestClient $client, string $title = 'Hello world thread', string $message = 'First post body', int $node = self::GENERAL): int
    {
        $response = $client->post("/forums/{$node}/post-thread", ['title' => $title, 'message' => $message])->assertRedirect('/threads/');
        preg_match('~/threads/(\d+)~', $response->location(), $m);
        $this->pass();
        return (int) $m[1];
    }

    protected function reply(TestClient $client, int $threadId, string $message): int
    {
        $data = $client->postJson("/threads/{$threadId}/reply", ['message' => $message])->assertOk()->json();
        $this->pass();
        return (int) $data['post_id'];
    }

    /** Moves past the flood interval. */
    protected function pass(): void
    {
        $this->clock->advance(Duration::fromSeconds(30));
    }

    /**
     * @return array<string, mixed>
     */
    protected function thread(int $id): array
    {
        return $this->row('SELECT * FROM threads WHERE id = ?', [$id]) ?? [];
    }

    /**
     * @return array<string, mixed>
     */
    protected function node(int $id): array
    {
        return $this->row('SELECT * FROM nodes WHERE id = ?', [$id]) ?? [];
    }
}
