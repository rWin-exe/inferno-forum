<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Forum\ExpertService;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Settings;
use Inferno\System\BackgroundTasks;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Time\Duration;

/**
 * Community experts: earned in a forum from accepted solutions and helpful
 * votes, shown beside posts, on the forum and on the profile; they lapse
 * when the answers no longer carry them, and coming back soon isn't
 * announced again.
 */
final class ExpertTest extends ForumTestCase
{

    protected function setUp(): void
    {
        parent::setUp();
        $this->app()->container->get(Settings::class)->save(['expert_min_solutions' => 2, 'expert_votes_per_solution' => 2, 'expert_window_days' => 365]);
        static::$db->update('nodes', ['forum_mode' => 'questions'], ['id' => self::QUESTIONS]);
    }

    public function testSolutionsAndHelpfulVotesMakeExperts(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $first = $this->answeredQuestion($mira, $jonas, 'Restart the router.');
        $this->solve($mira, $first);
        self::assertSame(0, $this->expertCount());

        $second = $this->answeredQuestion($mira, $jonas, 'Update the firmware.');
        $this->solve($mira, $second);
        self::assertSame([[self::QUESTIONS, 2, 0]], $this->experts('Jonas'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'expert' AND content_type = 'node' AND content_id = ?", [self::QUESTIONS]));
        $jonas->get('/alerts')->assertOk()->assertSee('Your answers in “Questions &amp; Help” helped so often that you are now an expert there.')
            ->assertSee('<span class="avatar avatar--m alert-item__board" aria-hidden="true">');

        // The badge is shown beside posts in that forum only.
        $thread = (int) $this->scalar('SELECT thread_id FROM posts WHERE id = ?', [$second]);
        $page = $mira->follow($mira->get("/threads/{$thread}"))->body();
        self::assertStringContainsString('<span class="expert-badge" title="2 solutions in this forum">', $page);
        $talk = $this->startThread($jonas, 'Weekend plans');
        self::assertStringNotContainsString('expert-badge', $mira->follow($mira->get("/threads/{$talk}"))->body());

        $mira->follow($mira->get('/forums/' . self::QUESTIONS))->assertSee('Experts in this forum')->assertSee('<span class="subtle small">2 solutions</span>');
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertOk()->assertDontSee('Experts in this forum');
        $mira->follow($mira->get('/members/' . $this->userId('Jonas')))->assertSee('Expert in')->assertSee('Questions &amp; Help');

        // Helpful votes count too: here two votes make one solution.
        $kim = $this->memberClient('Kim');
        $third = $this->answeredQuestion($mira, $kim, 'Move it higher up.');
        $this->solve($mira, $third);
        $fourth = $this->answeredQuestion($mira, $kim, 'Use the 5 GHz band.');
        foreach (['Lea', 'Ben'] as $voter) {
            $this->memberClient($voter)->postJson("/posts/{$fourth}/helpful", ['helpful' => '1'])->assertOk();
        }
        self::assertSame([[self::QUESTIONS, 1, 2]], $this->experts('Kim'));
        $mira->follow($mira->get('/forums/' . self::QUESTIONS))->assertSee('<span class="subtle small">1 solution · 2 helpful votes</span>');

        // Answers to one's own question never count.
        $own = $this->answeredQuestion($mira, $mira, 'Never mind, I found it.');
        $this->solve($mira, $own);
        $own2 = $this->answeredQuestion($mira, $mira, 'Found this one too.');
        $this->solve($mira, $own2);
        self::assertSame([], $this->experts('Mira'));
    }

    public function testExpertsLapseAndComingBackSoonIsNotAnnouncedAgain(): void
    {
        $this->countersMayDrift = true; // back-dates posts by hand
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $first = $this->answeredQuestion($mira, $jonas, 'Restart the router.');
        $this->solve($mira, $first);
        $second = $this->answeredQuestion($mira, $jonas, 'Update the firmware.');
        $this->solve($mira, $second);
        self::assertCount(1, $this->experts('Jonas'));

        $mira->postJson("/posts/{$second}/solution", ['mark' => '0'])->assertOk();
        self::assertSame([], $this->experts('Jonas'));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM node_experts WHERE lapsed_at > 0'), 'Remembered for a while.');
        $mira->follow($mira->get('/forums/' . self::QUESTIONS))->assertOk()->assertDontSee('Experts in this forum');

        $this->solve($mira, $second);
        self::assertCount(1, $this->experts('Jonas'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'expert'"), 'Back soon: not announced again.');

        // A ban takes it away at the next refresh; so do answers ageing out of the window.
        static::$db->insert('bans', ['user_id' => $this->userId('Jonas'), 'banned_by_user_id' => 1, 'reason' => '', 'created_at' => time(), 'expires_at' => 0], idColumn: null);
        $experts = $this->app()->container->get(ExpertService::class);
        $experts->refresh();
        self::assertSame([], $this->experts('Jonas'));
        static::$db->delete('bans', ['user_id' => $this->userId('Jonas')]);
        $experts->refresh();
        self::assertCount(1, $this->experts('Jonas'));
        static::$db->execute('UPDATE posts SET created_at = created_at - ? WHERE user_id = ?', [400 * 86400, $this->userId('Jonas')]);
        $experts->refresh();
        self::assertSame([], $this->experts('Jonas'));
    }

    public function testTheBackgroundTaskRefreshesHourlyAndWhenTheRulesChange(): void
    {
        $this->countersMayDrift = true; // deletes a thread by hand
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $threads = [];
        foreach (['Restart the router.', 'Update the firmware.'] as $answer) {
            $post = $this->answeredQuestion($mira, $jonas, $answer);
            $this->solve($mira, $post);
            $threads[] = (int) $this->scalar('SELECT thread_id FROM posts WHERE id = ?', [$post]);
        }
        $this->cron();
        self::assertCount(1, $this->experts('Jonas'));

        // Changed behind the services' back (as a bulk tool might): caught by the hourly run, not before.
        static::$db->update('threads', ['state' => 'deleted'], ['id' => $threads[0]]);
        $this->cron();
        self::assertCount(1, $this->experts('Jonas'), 'Not again within the hour.');
        $this->clock->advance(Duration::fromMinutes(61));
        $this->cron();
        self::assertSame([], $this->experts('Jonas'));

        // New rules apply at the next run, without waiting an hour; coming back soon isn't announced again.
        $this->app()->container->get(Settings::class)->save(['expert_min_solutions' => 1]);
        $this->cron();
        self::assertSame([[self::QUESTIONS, 1, 0]], $this->experts('Jonas'));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'expert'"));

        // 0 turns experts off: none are kept or shown.
        $this->app()->container->get(Settings::class)->save(['expert_min_solutions' => 0]);
        $this->cron();
        self::assertSame(0, $this->expertCount());
        $mira->follow($mira->get('/forums/' . self::QUESTIONS))->assertOk()->assertDontSee('Experts in this forum');
        $mira->follow($mira->get('/members/' . $this->userId('Jonas')))->assertOk()->assertDontSee('Expert in');
    }

    public function testProfilesListOnlyForumsTheViewerCanSee(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        foreach (['Restart the router.', 'Update the firmware.'] as $answer) {
            $post = $this->answeredQuestion($mira, $jonas, $answer);
            $this->solve($mira, $post);
        }
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Guest->value, self::QUESTIONS, ['forum.view' => PermissionValue::Never]);
        $permissions->rebuildAll();
        $guest = $this->newClient();
        $guest->follow($guest->get('/members/' . $this->userId('Jonas')))->assertOk()->assertDontSee('Expert in');
        $mira->follow($mira->get('/members/' . $this->userId('Jonas')))->assertSee('Expert in');
    }

    /** One run of the background task, in its own application as cron's own process would be. */
    private function cron(): void
    {
        $this->app()->container->get(BackgroundTasks::class)->run('experts');
    }

    /** Asks a question and lets $who answer it; returns the answer's post id. */
    private function answeredQuestion(TestClient $asker, TestClient $who, string $answer): int
    {
        $response = $asker->post('/forums/' . self::QUESTIONS . '/post-thread', ['title' => 'Question ' . bin2hex(random_bytes(3)), 'message' => 'How do I fix this?'])->assertRedirect('/threads/');
        preg_match('~/threads/(\d+)~', $response->location(), $m);
        $this->pass();
        return $this->reply($who, (int) $m[1], $answer);
    }

    private function solve(TestClient $asker, int $postId): void
    {
        $asker->postJson("/posts/{$postId}/solution", ['mark' => '1'])->assertOk();
    }

    /** @return list<array{0: int, 1: int, 2: int}> forum, solutions and votes of a member's current expert standing */
    private function experts(string $name): array
    {
        return array_map(
            static fn (array $r): array => [(int) $r['node_id'], (int) $r['solutions'], (int) $r['votes']],
            static::$db->select('SELECT node_id, solutions, votes FROM node_experts WHERE user_id = ? AND lapsed_at = 0 ORDER BY node_id', [$this->userId($name)]),
        );
    }

    private function expertCount(): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM node_experts WHERE lapsed_at = 0');
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
