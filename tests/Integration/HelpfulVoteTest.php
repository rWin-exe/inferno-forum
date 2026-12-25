<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Moderation\ContentPurger;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\DataExporter;
use Inferno\Settings\Settings;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;

/**
 * Helpful votes on replies in question threads: who may vote, the count,
 * reading the most helpful replies first, and what happens to votes when
 * an account or a post goes.
 */
final class HelpfulVoteTest extends ForumTestCase
{
    public function testMembersVoteRepliesHelpfulOncePrivately(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->ask($mira);
        $jonas = $this->memberClient('Jonas');
        $answer = $this->reply($jonas, $thread, 'Restart the router first.');
        $lea = $this->memberClient('Lea');
        $kim = $this->memberClient('Kim');

        self::assertSame(['voted' => true, 'count' => 1], $this->vote($lea, $answer, true));
        self::assertSame(['voted' => true, 'count' => 1], $this->vote($lea, $answer, true), 'One vote per member.');
        self::assertSame(['voted' => true, 'count' => 2], $this->vote($kim, $answer, true));
        self::assertSame(['voted' => false, 'count' => 1], $this->vote($lea, $answer, false));
        self::assertSame(1, (int) $this->scalar('SELECT vote_count FROM posts WHERE id = ?', [$answer]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM post_votes WHERE post_id = ?', [$answer]));

        // Not one's own reply, not the question, not in discussions.
        $jonas->postJson("/posts/{$answer}/helpful", ['helpful' => '1'])->assertStatus(403);
        $question = (int) $this->thread($thread)['first_post_id'];
        $lea->postJson("/posts/{$question}/helpful", ['helpful' => '1'])->assertStatus(403);
        $talk = $this->startThread($mira, 'Just chatting');
        $chat = $this->reply($jonas, $talk, 'Nice weather today.');
        $lea->postJson("/posts/{$chat}/helpful", ['helpful' => '1'])->assertStatus(403);
        $this->newClient()->post("/posts/{$answer}/helpful", ['helpful' => '1'])->assertRedirect('/login');

        // Voters see the button pressed; others see only the count, never who voted.
        $page = $kim->follow($kim->get("/posts/{$answer}"))->body();
        self::assertMatchesRegularExpression('~<button class="post-action is-active" type="submit" aria-pressed="true">.*?Helpful <span class="post-action__count" data-helpful-count >1</span>~s', $page);
        $jonas->follow($jonas->get("/posts/{$answer}"))->assertSee('1 member found this helpful')->assertDontSee('Kim found');
        $this->newClient()->follow($this->newClient()->get("/threads/{$thread}"))->assertSee('1 member found this helpful');

        // Forums decide who may vote.
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, self::QUESTIONS, ['forum.vote_answers' => PermissionValue::Never]);
        $permissions->rebuildAll();
        $this->memberClient('Ben')->postJson("/posts/{$answer}/helpful", ['helpful' => '1'])->assertStatus(403);
    }

    public function testRepliesCanBeReadMostHelpfulFirst(): void
    {
        $this->app()->container->get(Settings::class)->save(['posts_per_page' => 5]);
        $mira = $this->memberClient('Mira');
        $thread = $this->ask($mira);
        $jonas = $this->memberClient('Jonas');
        $replies = [];
        foreach (range(1, 6) as $n) {
            $replies[$n] = $this->reply($jonas, $thread, "Answer number {$n}");
        }
        $lea = $this->memberClient('Lea');
        $kim = $this->memberClient('Kim');
        $this->vote($lea, $replies[5], true);
        $this->vote($kim, $replies[5], true);
        $this->vote($lea, $replies[2], true);

        $sorted = $mira->follow($mira->get("/threads/{$thread}?order=helpful"));
        $body = $sorted->body();
        self::assertMatchesRegularExpression('~order=helpful" aria-current="page">.*?Most helpful first</a>~s', $body);
        $positions = array_map(static fn (string $text): int|false => strpos($body, $text), ['It keeps dropping.', 'Answer number 5', 'Answer number 2', 'Answer number 1', 'Answer number 3']);
        self::assertSame($positions, array_values(array_filter($positions, 'is_int')));
        $sorted2 = $positions;
        sort($sorted2);
        self::assertSame($sorted2, $positions, 'The question, then the most helpful replies, then the rest in the order they were written.');
        self::assertStringNotContainsString('Answer number 4', $body, 'Five posts a page.');
        self::assertStringContainsString('order=helpful&amp;page=2', $body);
        self::assertStringContainsString('<link rel="canonical" href="http://localhost/threads/' . $thread . '/', $body);
        self::assertStringNotContainsString('data-live-updates', $body);

        $second = $mira->get($this->threadUrl($mira, $thread) . '?order=helpful&page=2')->assertOk()->body();
        self::assertStringContainsString('Answer number 4', $second);
        self::assertStringContainsString('Answer number 6', $second);
        // Discussions have no such order.
        $talk = $this->startThread($mira, 'Just chatting');
        $mira->follow($mira->get("/threads/{$talk}?order=helpful"))->assertDontSee('Most helpful first');
    }

    public function testVotesGoWithTheAccountAndWithThePost(): void
    {
        $this->countersMayDrift = true; // purges a post without the moderation step that recounts its thread
        $mira = $this->memberClient('Mira');
        $thread = $this->ask($mira);
        $jonas = $this->memberClient('Jonas');
        $answer = $this->reply($jonas, $thread, 'Restart the router first.');
        $other = $this->reply($jonas, $thread, 'Or move it higher up.');
        $lea = $this->memberClient('Lea');
        $this->vote($lea, $answer, true);
        $this->vote($lea, $other, true);
        $this->vote($this->memberClient('Kim'), $other, true);

        $leaId = (int) $this->scalar("SELECT id FROM users WHERE username = 'Lea'");
        $user = $this->app()->container->get(UserRepository::class)->find($leaId);
        self::assertNotNull($user);
        $path = $this->app()->container->get(DataExporter::class)->export($user);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path) === true);
        $votes = json_decode((string) $zip->getFromName('helpful_votes.json'), true);
        $zip->close();
        unlink($path);
        self::assertIsArray($votes);
        self::assertSame([$answer, $other], array_column($votes, 'post_id'));

        $this->app()->container->get(AccountEraser::class)->erase($user);
        self::assertSame([0, 1], [(int) $this->scalar('SELECT vote_count FROM posts WHERE id = ?', [$answer]), (int) $this->scalar('SELECT vote_count FROM posts WHERE id = ?', [$other])]);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM post_votes'));

        $this->app()->container->get(ContentPurger::class)->purgePosts([$other]);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM post_votes'));
    }

    /** @return array{voted: bool, count: int} */
    private function vote(TestClient $client, int $postId, bool $helpful): array
    {
        $data = $client->postJson("/posts/{$postId}/helpful", ['helpful' => $helpful ? '1' : '0'])->assertOk()->json();
        return ['voted' => $data['voted'], 'count' => $data['count']];
    }

    private function ask(TestClient $client): int
    {
        static::$db->update('nodes', ['forum_mode' => 'questions'], ['id' => self::QUESTIONS]);
        $response = $client->post('/forums/' . self::QUESTIONS . '/post-thread', ['title' => 'How do I fix my Wi-Fi?', 'message' => 'It keeps dropping.'])->assertRedirect('/threads/');
        preg_match('~/threads/(\d+)~', $response->location(), $m);
        $this->pass();
        return (int) $m[1];
    }

    private function threadUrl(TestClient $client, int $thread): string
    {
        return $client->get("/threads/{$thread}")->location();
    }
}
