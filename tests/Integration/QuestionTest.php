<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Tests\Support\TestClient;

final class QuestionTest extends ForumTestCase
{
    public function testForumsDecideWhetherThreadsAreQuestions(): void
    {
        $this->setMode(self::QUESTIONS, 'questions');
        $this->setMode(self::GENERAL, 'mixed');
        $mira = $this->memberClient('Mira');

        $mira->get('/forums/' . self::QUESTIONS . '/post-thread')->assertSee('Threads in this forum are questions');
        $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertSee('name="thread_type"');

        self::assertSame('question', $this->type($this->ask($mira, self::QUESTIONS, ['thread_type' => 'discussion'])));
        self::assertSame('question', $this->type($this->ask($mira, self::GENERAL)));
        self::assertSame('discussion', $this->type($this->ask($mira, self::GENERAL, ['thread_type' => 'discussion'])));
        self::assertSame('discussion', $this->type($this->ask($mira, 6, ['thread_type' => 'question'])), 'Questions are off in other forums.');
    }

    public function testTheAuthorMarksTheReplyThatSolvesTheQuestion(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->ask($mira, self::QUESTIONS);
        $answer = $this->reply($jonas, $thread, 'Restart the router.');

        $mira->post("/posts/{$answer}/solution", ['mark' => '1'])->assertRedirect("/posts/{$answer}");

        self::assertSame($answer, (int) $this->thread($thread)['solution_post_id']);
        self::assertSame(1, $this->solutions('Jonas'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'solution' AND content_id = ?", [$answer]));
        $page = $mira->follow($mira->get("/threads/{$thread}"));
        $page->assertSee('Solution by Jonas')->assertSee('Restart the router.')->assertSee('is-solution')->assertSee('Unmark solution');
        $mira->follow($mira->get('/forums/' . self::QUESTIONS))->assertSee('pill pill--success');
        $this->memberClient('Ken')->follow($this->newClient()->get("/members/{$this->userId('Jonas')}"))->assertSee('Solutions');
    }

    public function testOnlyTheAuthorAndModeratorsMarkSolutions(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $ken = $this->memberClient('Ken');
        $thread = $this->ask($mira, self::QUESTIONS);
        $answer = $this->reply($jonas, $thread, 'An answer');

        $ken->post("/posts/{$answer}/solution", ['mark' => '1'])->assertStatus(403);
        $jonas->post("/posts/{$answer}/solution", ['mark' => '1'])->assertStatus(403);
        $mira->post('/posts/' . $this->thread($thread)['first_post_id'] . '/solution', ['mark' => '1'])->assertStatus(403);
        $this->view($ken, $thread)->assertDontSee('Mark as solution');
        $this->view($mira, $thread)->assertSee('Mark as solution');

        $discussion = $this->startThread($mira, 'Just chatting');
        $reply = $this->reply($jonas, $discussion, 'Hi');
        $mira->post("/posts/{$reply}/solution", ['mark' => '1'])->assertStatus(403);
        self::assertSame(0, (int) $this->thread($thread)['solution_post_id']);
    }

    public function testChangingTheSolutionMovesTheCount(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $ken = $this->memberClient('Ken');
        $thread = $this->ask($mira, self::QUESTIONS);
        $first = $this->reply($jonas, $thread, 'First idea');
        $second = $this->reply($ken, $thread, 'Better idea');

        $mira->post("/posts/{$first}/solution", ['mark' => '1']);
        $mira->post("/posts/{$second}/solution", ['mark' => '1']);
        self::assertSame([0, 1], [$this->solutions('Jonas'), $this->solutions('Ken')]);

        $mira->post("/posts/{$first}/solution", ['mark' => '0']); // not the solution: nothing to unmark
        self::assertSame($second, (int) $this->thread($thread)['solution_post_id']);
        $mira->post("/posts/{$second}/solution", ['mark' => '0'])->assertRedirect();
        self::assertSame(0, (int) $this->thread($thread)['solution_post_id']);
        self::assertSame([0, 0], [$this->solutions('Jonas'), $this->solutions('Ken')]);
    }

    public function testAnswersToYourOwnQuestionDoNotCount(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->ask($mira, self::QUESTIONS);
        $own = $this->reply($mira, $thread, 'Found it myself');

        $mira->post("/posts/{$own}/solution", ['mark' => '1'])->assertRedirect();

        self::assertSame($own, (int) $this->thread($thread)['solution_post_id']);
        self::assertSame(0, $this->solutions('Mira'));
    }

    public function testDeletingTheSolutionReopensTheQuestion(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->ask($mira, self::QUESTIONS);
        $answer = $this->reply($jonas, $thread, 'An answer');
        $mira->post("/posts/{$answer}/solution", ['mark' => '1']);

        $admin = $this->adminClient();
        $admin->post("/posts/{$answer}/delete", ['reason' => 'Wrong'])->assertRedirect();
        self::assertSame(0, (int) $this->thread($thread)['solution_post_id']);
        self::assertSame(0, $this->solutions('Jonas'));

        $admin->post("/posts/{$answer}/restore")->assertRedirect();
        self::assertSame(0, (int) $this->thread($thread)['solution_post_id'], 'Restoring does not mark it again.');
    }

    public function testSolutionsCountOnlyWhileTheThreadIsVisible(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->ask($mira, self::QUESTIONS);
        $answer = $this->reply($jonas, $thread, 'An answer');
        $mira->post("/posts/{$answer}/solution", ['mark' => '1']);
        $admin = $this->adminClient();
        $firstPost = (int) $this->thread($thread)['first_post_id'];

        $admin->post("/posts/{$firstPost}/delete")->assertRedirect();
        self::assertSame(0, $this->solutions('Jonas'));
        $admin->post("/threads/{$thread}/moderate", ['action' => 'restore'])->assertRedirect();
        self::assertSame(1, $this->solutions('Jonas'));
        $admin->post("/posts/{$firstPost}/delete", ['hard' => '1'])->assertRedirect();
        self::assertSame(0, $this->solutions('Jonas'));
    }

    public function testLockedQuestionsCanOnlyBeSolvedByModerators(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->ask($mira, self::QUESTIONS);
        $answer = $this->reply($jonas, $thread, 'An answer');
        $admin = $this->adminClient();
        $admin->post("/threads/{$thread}/moderate", ['action' => 'lock'])->assertRedirect();

        $mira->post("/posts/{$answer}/solution", ['mark' => '1'])->assertStatus(403);
        $admin->post("/posts/{$answer}/solution", ['mark' => '1'])->assertRedirect();

        self::assertSame($answer, (int) $this->thread($thread)['solution_post_id']);
        self::assertSame(['solution_mark'], static::$db->column("SELECT action FROM moderation_log WHERE action LIKE 'solution%'"));
    }

    public function testModeratorsTurnDiscussionsIntoQuestionsAndBack(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->startThread($mira, 'Is this a question?');
        $answer = $this->reply($jonas, $thread, 'It is now');
        $admin = $this->adminClient();

        $mira->get("/threads/{$thread}/type")->assertStatus(403);
        $mira->post("/threads/{$thread}/type", ['type' => 'question'])->assertStatus(403);
        $admin->get("/threads/{$thread}/type")->assertOk()->assertSee('Change the kind of thread');
        $admin->post("/threads/{$thread}/type", ['type' => 'question'])->assertRedirect('/threads/');
        self::assertSame('question', $this->type($thread));
        $mira->post("/posts/{$answer}/solution", ['mark' => '1'])->assertRedirect();
        self::assertSame(1, $this->solutions('Jonas'));

        $admin->post("/threads/{$thread}/type", ['type' => 'discussion'])->assertRedirect();
        self::assertSame(['discussion', 0], [$this->type($thread), $this->solutions('Jonas')]);
        $mira->follow($mira->get("/threads/{$thread}"))->assertDontSee('is-solution');

        // Its solution was only put away.
        $admin->post("/threads/{$thread}/type", ['type' => 'question'])->assertRedirect();
        self::assertSame(['question', $answer, 1], [$this->type($thread), (int) $this->thread($thread)['solution_post_id'], $this->solutions('Jonas')]);
    }

    public function testForumsListUnsolvedQuestions(): void
    {
        $this->setMode(self::GENERAL, 'mixed');
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $solved = $this->ask($mira, self::GENERAL, ['title' => 'Solved question']);
        $this->ask($mira, self::GENERAL, ['title' => 'Open question']);
        $this->ask($mira, self::GENERAL, ['title' => 'Just a discussion', 'thread_type' => 'discussion']);
        $mira->post('/posts/' . $this->reply($jonas, $solved, 'Answer') . '/solution', ['mark' => '1']);

        $list = $mira->follow($mira->get('/forums/' . self::GENERAL . '?unsolved=1'));
        $list->assertSee('Open question')->assertDontSee('Solved question')->assertDontSee('Just a discussion')->assertSee('1 thread');
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertSee('Just a discussion')->assertSee('Unsolved questions');
        // Forums without questions have no such filter.
        $mira->follow($mira->get('/forums/6?unsolved=1'))->assertDontSee('Unsolved questions');
    }

    public function testRebuildingMemberCountersRecomputesSolutions(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->ask($mira, self::QUESTIONS);
        $mira->post('/posts/' . $this->reply($jonas, $thread, 'Answer') . '/solution', ['mark' => '1']);
        static::$db->execute("UPDATE users SET solution_count = 42 WHERE username IN ('Jonas', 'Mira')");

        $this->adminClient()->post('/admin/tools', ['tool' => 'members'])->assertRedirect('/admin/tools');

        self::assertSame([1, 0], [$this->solutions('Jonas'), $this->solutions('Mira')]);
    }

    private function setMode(int $nodeId, string $mode): void
    {
        static::$db->update('nodes', ['forum_mode' => $mode], ['id' => $nodeId]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function ask(TestClient $client, int $nodeId, array $fields = []): int
    {
        if ($nodeId === self::QUESTIONS && $this->scalar('SELECT forum_mode FROM nodes WHERE id = ?', [self::QUESTIONS]) === 'discussions') {
            $this->setMode(self::QUESTIONS, 'questions');
        }
        $response = $client->post("/forums/{$nodeId}/post-thread", ['title' => 'How do I fix my Wi-Fi?', 'message' => 'It keeps dropping.', 'thread_type' => 'question', ...$fields])
            ->assertRedirect('/threads/');
        preg_match('~/threads/(\d+)~', $response->location(), $m);
        $this->pass();
        return (int) $m[1];
    }

    private function type(int $thread): string
    {
        return (string) $this->thread($thread)['thread_type'];
    }

    private function solutions(string $username): int
    {
        return (int) $this->scalar('SELECT solution_count FROM users WHERE username = ?', [$username]);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }

    private function view(TestClient $client, int $thread): \Inferno\Tests\Support\TestResponse
    {
        return $client->follow($client->get("/threads/{$thread}"))->assertOk();
    }
}
