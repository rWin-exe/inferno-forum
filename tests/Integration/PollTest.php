<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Time\Duration;

final class PollTest extends ForumTestCase
{
    public function testMembersStartAThreadWithAPoll(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->threadWithPoll($mira, ['poll_options' => ['Tabs', 'Spaces', '', 'Both']]);

        self::assertTrue((bool) $this->thread($thread)['has_poll']);
        self::assertSame('Which indentation?', $this->scalar('SELECT question FROM polls WHERE thread_id = ?', [$thread]));
        self::assertSame(['Tabs', 'Spaces', 'Both'], static::$db->column('SELECT label FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$thread]));

        $page = $this->view($mira, $thread);
        $page->assertSee('Which indentation?')->assertSee('name="choice[]"')->assertSee('type="radio"');
        $mira->follow($mira->get('/forums/' . self::GENERAL))->assertSee('icon-poll');
    }

    public function testThreadsWithoutPollFieldsHaveNoPoll(): void
    {
        $thread = $this->startThread($this->memberClient('Mira'));

        self::assertFalse((bool) $this->thread($thread)['has_poll']);
        self::assertNull($this->row('SELECT * FROM polls WHERE thread_id = ?', [$thread]));
    }

    public function testAnInvalidPollKeepsTheThreadFromBeingCreated(): void
    {
        $mira = $this->memberClient('Mira');
        $mira->post('/forums/' . self::GENERAL . '/post-thread', [
            'title' => '',
            'message' => 'Body',
            'poll_question' => 'Only one answer?',
            'poll_options' => ['Yes', 'yes'],
        ])->assertRedirect();

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM threads'));
        $form = $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertOk();
        // Both problems are reported at once, and the poll section stays open with the input.
        $form->assertSee('id="title-error"')->assertSee('id="poll_options-error"')->assertSee('Each answer can appear only once.');
        $form->assertSee('value="Only one answer?"')->assertSee('<details class="poll-builder" open');
    }

    public function testSingleChoiceVotesAreCountedOnce(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->threadWithPoll($mira);
        [$tabs, $spaces] = $this->optionIds($thread);

        $jonas->post("/threads/{$thread}/poll/vote", ['choice' => [$tabs]])->assertRedirect("/threads/{$thread}/");
        $jonas->post("/threads/{$thread}/poll/vote", ['choice' => [$spaces]])->assertStatus(409);
        $jonas->post("/threads/{$thread}/poll/vote", ['choice' => [$tabs, $spaces]])->assertRedirect(); // too many: 422 → back
        $this->assertCounts($thread, voters: 1, counts: [1, 0]);

        $this->view($jonas, $thread)->assertSee('poll__results')->assertSee('Your choice')->assertDontSee('name="choice[]"');
    }

    public function testMultipleChoicePollsEnforceTheLimit(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->threadWithPoll($mira, ['poll_options' => ['A', 'B', 'C', 'D'], 'poll_multiple' => '1', 'poll_max_choices' => '2']);
        [$a, $b, $c] = $this->optionIds($thread);

        $mira->postJson("/threads/{$thread}/poll/vote", ['choice' => [$a, $b, $c]])->assertStatus(422);
        $mira->postJson("/threads/{$thread}/poll/vote", ['choice' => [999_999]])->assertStatus(422);
        $mira->postJson("/threads/{$thread}/poll/vote", ['choice' => []])->assertStatus(422);
        $json = $mira->postJson("/threads/{$thread}/poll/vote", ['choice' => [$a, $c]])->assertOk()->json();

        $this->assertCounts($thread, voters: 1, counts: [1, 0, 1, 0]);
        self::assertStringContainsString('poll__results', (string) $json['html']);
        self::assertSame('Your vote has been counted.', $json['message']);
    }

    public function testVotesCanBeChangedAndWithdrawnWhenAllowed(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->threadWithPoll($mira, ['poll_change_vote' => '1']);
        [$tabs, $spaces] = $this->optionIds($thread);

        $mira->post("/threads/{$thread}/poll/vote", ['choice' => [$tabs]])->assertRedirect();
        $mira->post("/threads/{$thread}/poll/vote", ['choice' => [$spaces]])->assertRedirect();
        $this->assertCounts($thread, voters: 1, counts: [0, 1]);
        $this->view($mira, $thread)->assertSee('Change your vote')->assertSee('Withdraw vote');

        $mira->post("/threads/{$thread}/poll/withdraw")->assertRedirect();
        $this->assertCounts($thread, voters: 0, counts: [0, 0]);
        $mira->post("/threads/{$thread}/poll/withdraw")->assertRedirect(); // nothing left to withdraw
        $this->assertCounts($thread, voters: 0, counts: [0, 0]);
    }

    public function testWithdrawingIsNotPossibleWhenVotesAreFinal(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->threadWithPoll($mira);
        $mira->post("/threads/{$thread}/poll/vote", ['choice' => [$this->optionIds($thread)[0]]]);

        $mira->post("/threads/{$thread}/poll/withdraw")->assertStatus(403);
        $this->assertCounts($thread, voters: 1, counts: [1, 0]);
    }

    public function testResultsAfterVotingStayHiddenUntilTheMemberVotes(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->threadWithPoll($mira, ['poll_results' => 'after_vote']);
        $jonas->post("/threads/{$thread}/poll/vote", ['choice' => [$this->optionIds($thread)[0]]]);

        $this->view($mira, $thread)->assertDontSee('poll__results')->assertSee('Results are shown after you vote.');
        $this->view($this->newClient(), $thread)->assertDontSee('poll__results')->assertSee('Log in to vote');
        $this->view($jonas, $thread)->assertSee('poll__results');
    }

    public function testResultsAfterClosingAreHiddenFromEveryoneUntilTheEnd(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->threadWithPoll($mira, ['poll_results' => 'after_close', 'poll_close_days' => '2']);
        $mira->post("/threads/{$thread}/poll/vote", ['choice' => [$this->optionIds($thread)[0]]]);

        $this->view($mira, $thread)->assertDontSee('poll__results')->assertSee('You have voted.');
        $this->view($this->adminClient(), $thread)->assertDontSee('poll__results');

        $this->clock->advance(Duration::fromSeconds(3 * 86_400));
        $this->view($mira, $thread)->assertSee('poll__results')->assertSee('Ended');
        $this->newClient()->post("/threads/{$thread}/poll/vote", ['choice' => [$this->optionIds($thread)[1]]])->assertRedirect('/login');
    }

    public function testClosedPollsTakeNoVotesUntilReopened(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->threadWithPoll($mira);
        [$tabs] = $this->optionIds($thread);

        $mira->post("/threads/{$thread}/poll/close", ['close' => '1'])->assertRedirect();
        $jonas->post("/threads/{$thread}/poll/vote", ['choice' => [$tabs]])->assertStatus(403);
        $jonas->post("/threads/{$thread}/poll/close", ['close' => '0'])->assertStatus(403);

        $mira->post("/threads/{$thread}/poll/close", ['close' => '0'])->assertRedirect();
        $jonas->post("/threads/{$thread}/poll/vote", ['choice' => [$tabs]])->assertRedirect();
        $this->assertCounts($thread, voters: 1, counts: [1, 0]);
    }

    public function testVotingNeedsThePermissionAndAnOpenThread(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->threadWithPoll($mira);
        [$tabs] = $this->optionIds($thread);

        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Registered->value, self::GENERAL, ['forum.poll_vote' => PermissionValue::Deny]);
        $jonas->post("/threads/{$thread}/poll/vote", ['choice' => [$tabs]])->assertStatus(403);
        $this->view($jonas, $thread)->assertDontSee('name="choice[]"');

        $this->app()->container->get(PermissionService::class)->saveEntries(SystemGroup::Registered->value, self::GENERAL, []);
        $this->adminClient()->post("/threads/{$thread}/moderate", ['action' => 'lock'])->assertRedirect();
        $jonas->post("/threads/{$thread}/poll/vote", ['choice' => [$tabs]])->assertStatus(403);
    }

    public function testOnlyTheAuthorAndModeratorsManagePolls(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->threadWithPoll($mira);
        $plain = $this->startThread($mira, 'No poll yet');

        $jonas->get("/threads/{$thread}/poll/edit")->assertStatus(403);
        $jonas->post("/threads/{$thread}/poll/delete")->assertStatus(403);
        $jonas->get("/threads/{$plain}/poll/create")->assertStatus(403);

        // The author adds a poll to an existing thread.
        $mira->get("/threads/{$plain}/poll/create")->assertOk();
        $mira->post("/threads/{$plain}/poll/create", ['poll_question' => 'Later?', 'poll_options' => ['Yes', 'No']])->assertRedirect("/threads/{$plain}/");
        self::assertTrue((bool) $this->thread($plain)['has_poll']);
        $mira->post("/threads/{$plain}/poll/create", ['poll_question' => 'Twice?', 'poll_options' => ['Yes', 'No']])->assertStatus(403);

        // A moderator's change to someone else's poll is logged; the author's own changes are not.
        $this->adminClient()->post("/threads/{$thread}/poll/edit", [
            'poll_question' => 'Which indentation, really?',
            'poll_existing' => array_combine($this->optionIds($thread), ['Tabs', 'Spaces']),
        ])->assertRedirect();
        self::assertSame('Which indentation, really?', $this->scalar('SELECT question FROM polls WHERE thread_id = ?', [$thread]));
        self::assertSame(['poll_edit'], static::$db->column("SELECT action FROM moderation_log WHERE action LIKE 'poll%'"));
    }

    public function testEditingRemovesEmptiedAnswersWithTheirVotes(): void
    {
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $thread = $this->threadWithPoll($mira, ['poll_options' => ['Tabs', 'Spaces', 'Both']]);
        [$tabs, $spaces, $both] = $this->optionIds($thread);
        $mira->post("/threads/{$thread}/poll/vote", ['choice' => [$tabs]]);
        $jonas->post("/threads/{$thread}/poll/vote", ['choice' => [$spaces]]);

        $mira->post("/threads/{$thread}/poll/edit", [
            'poll_question' => 'Which indentation?',
            'poll_existing' => [$tabs => 'Tabs', $spaces => '', $both => 'Both'],
            'poll_options' => ['Neither'],
        ])->assertRedirect();

        self::assertSame(['Tabs', 'Both', 'Neither'], static::$db->column('SELECT label FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$thread]));
        self::assertSame(1, (int) $this->scalar('SELECT voter_count FROM polls WHERE thread_id = ?', [$thread]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM poll_votes WHERE option_id = ?', [$spaces]));
    }

    public function testDeletingThePollOrTheThreadRemovesEveryVote(): void
    {
        $mira = $this->memberClient('Mira');
        $first = $this->threadWithPoll($mira);
        $second = $this->threadWithPoll($mira, ['title' => 'Second poll thread']);
        foreach ([$first, $second] as $thread) {
            $mira->post("/threads/{$thread}/poll/vote", ['choice' => [$this->optionIds($thread)[0]]]);
        }

        $mira->post("/threads/{$first}/poll/delete")->assertRedirect("/threads/{$first}/");
        self::assertFalse((bool) $this->thread($first)['has_poll']);
        $this->adminClient()->post('/posts/' . $this->thread($second)['first_post_id'] . '/delete', ['hard' => '1'])->assertRedirect();

        foreach (['polls', 'poll_options', 'poll_votes'] as $table) {
            self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $table);
        }
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function threadWithPoll(TestClient $client, array $overrides = []): int
    {
        $response = $client->post('/forums/' . self::GENERAL . '/post-thread', [
            'title' => 'Poll thread',
            'message' => 'Vote below.',
            'poll_question' => 'Which indentation?',
            'poll_options' => ['Tabs', 'Spaces'],
            ...$overrides,
        ])->assertRedirect('/threads/');
        preg_match('~/threads/(\d+)~', $response->location(), $m);
        $this->pass();
        return (int) $m[1];
    }

    /**
     * @return list<int>
     */
    private function optionIds(int $thread): array
    {
        return array_map(intval(...), static::$db->column('SELECT id FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$thread]));
    }

    /**
     * @param list<int> $counts vote counts in option order
     */
    private function assertCounts(int $thread, int $voters, array $counts): void
    {
        self::assertSame($voters, (int) $this->scalar('SELECT voter_count FROM polls WHERE thread_id = ?', [$thread]), 'voters');
        self::assertSame($counts, array_map(intval(...), static::$db->column('SELECT vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$thread])), 'votes');
    }

    private function view(TestClient $client, int $thread): \Inferno\Tests\Support\TestResponse
    {
        return $client->follow($client->get("/threads/{$thread}"))->assertOk();
    }
}
