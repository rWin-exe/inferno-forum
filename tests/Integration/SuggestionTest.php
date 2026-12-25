<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Privacy\AccountEraser;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;

/**
 * Suggestion forums: members vote for the threads, and the team answers with
 * a status. Duplicates and merged threads bring their votes along.
 */
final class SuggestionTest extends ForumTestCase
{
    private const string FORUM = '/forums/' . self::SUGGESTIONS . '/feedback-ideas';

    private ?TestClient $team = null;

    public function testMembersVoteAndTheListFollowsTheirVotes(): void
    {
        [$mira, $jonas, $lena] = [$this->memberClient('Mira'), $this->memberClient('Jonas'), $this->memberClient('Lena')];
        $garden = $this->startThread($mira, 'A forum for gardeners', 'Many of us have one.', self::SUGGESTIONS);
        $chess = $this->startThread($jonas, 'A chess night', 'Every Friday?', self::SUGGESTIONS);
        self::assertSame(['suggestion', 'open', 0], $this->state($garden));

        self::assertSame(
            ['voted' => true, 'count' => 1, 'left' => null, 'count_text' => '1', 'unit' => 'vote', 'left_text' => ''],
            $jonas->postJson("/threads/{$garden}/vote", ['support' => '1'])->assertOk()->json(),
        );
        // Voting twice does not count twice.
        self::assertSame(1, $jonas->postJson("/threads/{$garden}/vote", ['support' => '1'])->assertOk()->json()['count']);
        // Without JavaScript, they come back to the page the button was on.
        $lena->post("/threads/{$garden}/vote", ['support' => '1', 'return' => self::FORUM . '?status=all'])->assertRedirect(self::FORUM . '?status=all');
        self::assertSame(2, $this->votes($garden));

        // Nobody votes for their own suggestion, and guests cannot vote.
        $mira->postJson("/threads/{$garden}/vote", ['support' => '1'])->assertStatus(403);
        $this->newClient()->post("/threads/{$garden}/vote", ['support' => '1'])->assertRedirect('/login');
        self::assertSame(2, $this->votes($garden));

        // Most votes first, though the other one is newer; each with its box.
        $list = $lena->get(self::FORUM)->assertOk()->assertSee('data-vote-form')->assertSee('vote for “A chess night”')->body();
        self::assertLessThan(strpos($list, 'A chess night'), strpos($list, 'A forum for gardeners'));
        self::assertMatchesRegularExpression('~aria-pressed="true"[^>]*>.*?data-vote-count>2</strong> <span class="vote__unit" data-vote-unit>votes</span><span class="visually-hidden">: vote for “A forum for gardeners”~s', $list);
        $lena->follow($lena->get("/threads/{$garden}"))->assertSee('Take your vote back')->assertSee('Not decided yet.');
        $mira->follow($mira->get("/threads/{$garden}"))->assertSee('This is your own suggestion')->assertDontSee('data-vote-form');
        $this->newClient()->get(self::FORUM)->assertOk()->assertDontSee('data-vote-form')->assertSee('class="vote__count">2</strong>');

        self::assertSame(['voted' => false, 'count' => 1], array_slice($lena->postJson("/threads/{$garden}/vote", ['support' => '0'])->assertOk()->json(), 0, 2));
        // Taking a vote back that was never given is no error.
        self::assertSame(1, $lena->postJson("/threads/{$garden}/vote", ['support' => '0'])->assertOk()->json()['count']);
    }

    public function testWithoutThePermissionNobodyVotes(): void
    {
        $garden = $this->startThread($this->memberClient('Mira'), 'A forum for gardeners', 'Many of us have one.', self::SUGGESTIONS);
        $jonas = $this->memberClient('Jonas');
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Registered->value, self::SUGGESTIONS, ['forum.vote_suggestions' => PermissionValue::Never]);
        $permissions->rebuildAll();
        $jonas->postJson("/threads/{$garden}/vote", ['support' => '1'])->assertStatus(403);
        $jonas->get(self::FORUM)->assertOk()->assertDontSee('data-vote-form');

        // Other kinds of threads take no votes.
        $talk = $this->startThread($jonas, 'Just talking');
        $this->adminClient()->postJson("/threads/{$talk}/vote", ['support' => '1'])->assertStatus(403);
    }

    public function testVotesCanBeLimited(): void
    {
        static::$db->update('nodes', ['vote_limit' => 2], ['id' => self::SUGGESTIONS]);
        $mira = $this->memberClient('Mira');
        $ids = array_map(fn (string $title): int => $this->startThread($mira, $title, 'What do you think?', self::SUGGESTIONS), ['First idea', 'Second idea', 'Third idea']);
        $jonas = $this->memberClient('Jonas');

        $jonas->get(self::FORUM)->assertOk()->assertSee('You have 2 of 2 votes left in this forum.');
        self::assertSame([1, 'You have 1 of 2 votes left in this forum.'], array_values(array_intersect_key($jonas->postJson("/threads/{$ids[0]}/vote", ['support' => '1'])->assertOk()->json(), ['left' => 0, 'left_text' => 0])));
        self::assertSame(0, $jonas->postJson("/threads/{$ids[1]}/vote", ['support' => '1'])->assertOk()->json()['left']);

        $refused = $jonas->postJson("/threads/{$ids[2]}/vote", ['support' => '1'])->assertStatus(409)->json();
        self::assertSame(['vote_limit', 'You have used all of your 2 votes in this forum. Take one back, or wait until the team is done with a suggestion you voted for.'], [$refused['code'], $refused['error']]);
        $jonas->follow($jonas->post("/threads/{$ids[2]}/vote", ['support' => '1', 'return' => self::FORUM]))->assertOk()->assertSee('You have used all of your 2 votes');
        self::assertSame(0, $this->votes($ids[2]));

        // What is done gives its vote back, and so does taking one back.
        $this->answer($ids[0], ['status' => 'done']);
        self::assertSame(0, $jonas->postJson("/threads/{$ids[2]}/vote", ['support' => '1'])->assertOk()->json()['left']);
        self::assertSame([1, 1, 1], array_map($this->votes(...), $ids));
        self::assertSame(1, $jonas->postJson("/threads/{$ids[1]}/vote", ['support' => '0'])->assertOk()->json()['left']);
    }

    public function testTheTeamSetsAStatusAndEverybodyInvolvedHearsOfIt(): void
    {
        [$mira, $jonas, $lena] = [$this->memberClient('Mira'), $this->memberClient('Jonas'), $this->memberClient('Lena')];
        $nobody = $this->memberClient('Nobody');
        $garden = $this->startThread($mira, 'A forum for gardeners', 'Many of us have one.', self::SUGGESTIONS);
        $jonas->postJson("/threads/{$garden}/vote", ['support' => '1'])->assertOk();
        $lena->post("/threads/{$garden}/watch")->assertRedirect();

        $jonas->get("/threads/{$garden}/suggestion")->assertStatus(403);
        $jonas->post("/threads/{$garden}/suggestion", ['status' => 'planned'])->assertStatus(403);
        $admin = $this->adminClient();
        $admin->follow($admin->get("/threads/{$garden}"))->assertSee("/threads/{$garden}/suggestion");
        $admin->get("/threads/{$garden}/suggestion")->assertOk()->assertSee('Set the status')->assertSee('value="duplicate"');
        $admin->follow($admin->post("/threads/{$garden}/suggestion", ['status' => 'planned', 'note' => "In **spring**, once the hall is free.\n\n![x](https://pictures.example.com/x.png)"]))
            ->assertOk()->assertSee('The status is saved.');

        // At the top of the thread, in its course, in the list and in the log.
        $page = $this->newClient()->get("/threads/{$garden}/a-forum-for-gardeners")->assertOk()
            ->assertSee('In <strong>spring</strong>, once the hall is free.')->assertSee(' set the status to “Planned”');
        self::assertStringNotContainsString('<img src="https://pictures.example.com', $page->body());
        $this->newClient()->get(self::FORUM)->assertSee('Planned</span>');
        $log = $this->row("SELECT * FROM moderation_log WHERE action = 'suggestion_status'") ?? [];
        self::assertSame([$garden, '{"suggestion_status":"planned"}'], [(int) $log['content_id'], str_replace(' ', '', (string) $log['details'])]);

        foreach (['Mira' => $mira, 'Jonas' => $jonas, 'Lena' => $lena] as $name => $client) {
            self::assertSame(['suggestion_status'], $this->alerts($name), $name);
            $client->get('/alerts')->assertSee('The suggestion “A forum for gardeners” is planned.');
        }
        self::assertSame([[], []], [$this->alerts('Nobody'), $this->alerts('Admin')]);

        // A corrected note is nobody's news, and the thread keeps one entry for it.
        $admin->post("/threads/{$garden}/suggestion", ['status' => 'planned', 'note' => 'In summer.'])->assertRedirect("/threads/{$garden}/");
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM thread_events WHERE thread_id = ? AND event = 'status'", [$garden]));
        $nobody->follow($nobody->get("/threads/{$garden}"))->assertSee('In summer.')->assertDontSee('spring');
        self::assertSame(['suggestion_status'], $this->alerts('Lena'));

        // Turned off by a member; a new status takes the place of an alert nobody has looked at yet.
        $jonas->post('/account/notifications', ['email_frequency' => 'instant', 'alerts' => ['reply']])->assertRedirect();
        $this->answer($garden, ['status' => 'in_progress']);
        $this->answer($garden, ['status' => 'done']);
        $lena->get('/alerts')->assertSee('The suggestion “A forum for gardeners” is done.')->assertDontSee('The team is working on the suggestion');
        self::assertSame([['suggestion_status'], ['suggestion_status', 'suggestion_status']], [$this->alerts('Jonas'), $this->alerts('Lena')]);

        // It is done, so the voting is over; the votes stay.
        $lena->postJson("/threads/{$garden}/vote", ['support' => '1'])->assertStatus(403);
        $jonas->postJson("/threads/{$garden}/vote", ['support' => '0'])->assertStatus(403);
        self::assertSame(1, $this->votes($garden));
    }

    public function testAStatusNeedsAKnownValueAndAShortNote(): void
    {
        $garden = $this->startThread($this->memberClient('Mira'), 'A forum for gardeners', 'Many of us have one.', self::SUGGESTIONS);
        $admin = $this->adminClient();
        foreach ([['status' => ''], ['status' => 'maybe'], ['status' => 'planned', 'note' => str_repeat('x', 1001)]] as $fields) {
            $admin->postJson("/threads/{$garden}/suggestion", $fields)->assertStatus(422);
        }
        self::assertSame(['suggestion', 'open', 0], $this->state($garden));
        // Only suggestions have a status.
        $talk = $this->startThread($admin, 'Just talking');
        $admin->get("/threads/{$talk}/suggestion")->assertStatus(403);
    }

    public function testDuplicatesPassTheirVotesOnAndTakeThemBack(): void
    {
        [$mira, $jonas, $lena, $kenji] = array_map($this->memberClient(...), ['Mira', 'Jonas', 'Lena', 'Kenji']);
        $garden = $this->startThread($mira, 'A forum for gardeners', 'Many of us have one.', self::SUGGESTIONS);
        $plants = $this->startThread($jonas, 'Plants need a place', 'A forum about plants, please.', self::SUGGESTIONS);
        $flowers = $this->startThread($lena, 'Flowers!', 'Where do I post mine?', self::SUGGESTIONS);
        foreach ([[$kenji, $plants], [$mira, $plants], [$lena, $plants], [$lena, $garden]] as [$client, $thread]) {
            $client->postJson("/threads/{$thread}/vote", ['support' => '1'])->assertOk();
        }

        // The original is named by its address or its number.
        $this->answer($plants, ['status' => 'duplicate', 'original' => 'http://localhost/threads/' . $garden . '/a-forum-for-gardeners#post-1']);
        // Its supporters and its author, but Mira not for her own, and Lena only once.
        self::assertSame([['Jonas', 'Kenji', 'Lena'], 3], [$this->supporters($garden), $this->votes($garden)]);
        self::assertSame(3, $this->votes($plants));
        $guest = $this->newClient();
        $guest->get("/threads/{$plants}/plants-need-a-place")->assertSee('This was suggested before:')->assertSee("href=\"/threads/{$garden}/a-forum-for-gardeners\"");
        $guest->get("/threads/{$garden}/a-forum-for-gardeners")->assertSee('Suggested here as well:')->assertSee("href=\"/threads/{$plants}/plants-need-a-place\"");

        // A duplicate of a duplicate belongs to the original.
        $this->answer($flowers, ['status' => 'duplicate', 'original' => (string) $plants]);
        self::assertSame($garden, (int) $this->thread($flowers)['duplicate_of']);
        self::assertSame(3, $this->votes($garden), 'Lena supports it already.');

        // Going round in circles is refused, and so is anything that is no suggestion.
        $admin = $this->adminClient();
        $talk = $this->startThread($admin, 'Just talking');
        foreach ([
            'A suggestion cannot be its own original.' => [$garden, (string) $garden],
            'That suggestion is a duplicate of this one already.' => [$garden, (string) $plants],
            'That thread is not a suggestion, or it is not visible.' => [$flowers, (string) $talk],
            'Enter the address or number of the original suggestion.' => [$flowers, 'gardens'],
        ] as $error => [$thread, $original]) {
            self::assertSame($error, $admin->postJson("/threads/{$thread}/suggestion", ['status' => 'duplicate', 'original' => $original])->assertStatus(422)->json()['errors']['original']);
        }

        // Open again, it has its own votes, and the original only those meant for it.
        $this->answer($plants, ['status' => 'open']);
        self::assertSame([['Lena'], 1], [$this->supporters($garden), $this->votes($garden)]);
        self::assertSame([3, 0], [$this->votes($plants), (int) $this->thread($plants)['duplicate_of']]);
    }

    public function testMergedSuggestionsUniteTheirVotes(): void
    {
        [$mira, $jonas, $lena, $kenji] = array_map($this->memberClient(...), ['Mira', 'Jonas', 'Lena', 'Kenji']);
        $garden = $this->startThread($mira, 'A forum for gardeners', 'Many of us have one.', self::SUGGESTIONS);
        $plants = $this->startThread($jonas, 'Plants need a place', 'A forum about plants, please.', self::SUGGESTIONS);
        $lena->postJson("/threads/{$garden}/vote", ['support' => '1'])->assertOk();
        $lena->postJson("/threads/{$plants}/vote", ['support' => '1'])->assertOk();
        $kenji->postJson("/threads/{$plants}/vote", ['support' => '1'])->assertOk();

        $admin = $this->adminClient();
        $confirm = $admin->post('/mod/threads', ['ids' => [$garden, $plants], 'action' => 'merge'])->location();
        $admin->post($confirm, ['target' => (string) $garden])->assertRedirect();
        self::assertNull($this->row('SELECT id FROM threads WHERE id = ?', [$plants]));
        self::assertSame([['Jonas', 'Kenji', 'Lena'], 3], [$this->supporters($garden), $this->votes($garden)]);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_votes WHERE thread_id = ?', [$plants]));
    }

    public function testAThreadKeepsItsVotesWhenItsKindChanges(): void
    {
        [$mira, $jonas] = [$this->memberClient('Mira'), $this->memberClient('Jonas')];
        $garden = $this->startThread($mira, 'A forum for gardeners', 'Many of us have one.', self::SUGGESTIONS);
        $jonas->postJson("/threads/{$garden}/vote", ['support' => '1'])->assertOk();
        $this->answer($garden, ['status' => 'planned', 'note' => 'In spring.']);

        $admin = $this->adminClient();
        $jonas->post("/threads/{$garden}/type", ['type' => 'discussion'])->assertStatus(403);
        $admin->get("/threads/{$garden}/type")->assertOk()->assertSee('Members vote for it');
        $admin->post("/threads/{$garden}/type", ['type' => 'discussion'])->assertRedirect("/threads/{$garden}/");
        self::assertSame(['discussion', '', 1], $this->state($garden));
        $jonas->follow($jonas->get("/threads/{$garden}"))->assertDontSee('data-vote-form')->assertDontSee('id="suggestion-status"');
        // A discussion stays among the active threads of the list.
        $jonas->get(self::FORUM)->assertSee('A forum for gardeners');

        $admin->post("/threads/{$garden}/type", ['type' => 'suggestion'])->assertRedirect();
        self::assertSame(['suggestion', 'planned', 1], $this->state($garden));
        $jonas->follow($jonas->get("/threads/{$garden}"))->assertSee('data-vote-form')->assertSee('In spring.');
        self::assertSame(['thread_type_discussion', 'thread_type_suggestion'], static::$db->column("SELECT action FROM moderation_log WHERE action LIKE 'thread_type%' ORDER BY id"));
    }

    public function testThreadsMovedIntoTheForumBecomeSuggestions(): void
    {
        $talk = $this->startThread($this->memberClient('Mira'), 'Could we have a garden forum?');
        $admin = $this->adminClient();
        $admin->post("/threads/{$talk}/moderate", ['action' => 'move', 'node_id' => (string) self::SUGGESTIONS])->assertRedirect();
        self::assertSame(['suggestion', 'open', 0], $this->state($talk));
        // Elsewhere, it stays one: the forum may be an archive of suggestions.
        $admin->post("/threads/{$talk}/moderate", ['action' => 'move', 'node_id' => (string) self::GENERAL])->assertRedirect();
        self::assertSame(['suggestion', 'open', 0], $this->state($talk));
        $admin->get('/forums/' . self::GENERAL . '/general-discussion')->assertOk()->assertSee('Open</span>')->assertDontSee('data-vote-form');
    }

    public function testTheListFiltersByStatusAndByOwnVotes(): void
    {
        [$mira, $jonas] = [$this->memberClient('Mira'), $this->memberClient('Jonas')];
        $ids = [];
        foreach (['Open idea', 'Planned idea', 'Finished idea', 'Refused idea', 'Repeated idea'] as $title) {
            $ids[$title] = $this->startThread($mira, $title, 'What do you think?', self::SUGGESTIONS);
        }
        $jonas->postJson("/threads/{$ids['Finished idea']}/vote", ['support' => '1'])->assertOk();
        $this->answer($ids['Planned idea'], ['status' => 'planned']);
        $this->answer($ids['Finished idea'], ['status' => 'done']);
        $this->answer($ids['Refused idea'], ['status' => 'declined']);
        $this->answer($ids['Repeated idea'], ['status' => 'duplicate', 'original' => (string) $ids['Open idea']]);
        $this->adminClient()->post("/threads/{$ids['Open idea']}/moderate", ['action' => 'stick'])->assertRedirect();

        $lists = [
            '' => ['Open idea', 'Planned idea'],
            '?status=planned' => ['Planned idea'],
            '?status=done' => ['Finished idea'],
            '?status=declined' => ['Refused idea'],
            '?status=all' => array_keys($ids),
            '?status=mine' => ['Finished idea'],
        ];
        foreach ($lists as $query => $expected) {
            $page = $jonas->get(self::FORUM . $query)->assertOk();
            foreach (array_keys($ids) as $title) {
                in_array($title, $expected, true) ? $page->assertSee('">' . $title . '<') : $page->assertDontSee('">' . $title . '<');
            }
        }
        // Pinned ones count as well; what nobody would find is not offered.
        $page = $jonas->get(self::FORUM);
        self::assertMatchesRegularExpression('~Open to votes <span class="count-pill">2</span>~', $page->body());
        self::assertMatchesRegularExpression('~status=all[^>]*>All <span class="count-pill">5</span>~', $page->body());
        $page->assertDontSee('status=in_progress');
        $jonas->get(self::FORUM . '?status=in_progress')->assertOk()->assertSee('No suggestions with this status');
        $mira->get(self::FORUM . '?status=mine')->assertOk()->assertSee('You have not voted for any suggestion here yet');
        // The chosen order goes along with the filter.
        $jonas->get(self::FORUM . '?sort=created&status=all')->assertOk()->assertSee('sort=created&amp;status=done');

        // Once all are dealt with, there are some all the same.
        $this->answer($ids['Open idea'], ['status' => 'done']);
        $this->answer($ids['Planned idea'], ['status' => 'done']);
        $jonas->get(self::FORUM)->assertOk()->assertSee('No suggestion is open to votes right now')->assertDontSee('No suggestions yet');
    }

    public function testErasedMembersLeaveNoVotes(): void
    {
        [$mira, $jonas] = [$this->memberClient('Mira'), $this->memberClient('Jonas')];
        $garden = $this->startThread($mira, 'A forum for gardeners', 'Many of us have one.', self::SUGGESTIONS);
        $jonas->postJson("/threads/{$garden}/vote", ['support' => '1'])->assertOk();
        $user = $this->app()->container->get(UserRepository::class)->findByUsername('Jonas');
        self::assertNotNull($user);
        $this->app()->container->get(AccountEraser::class)->erase($user, false);
        self::assertSame([0, 0], [$this->votes($garden), (int) $this->scalar('SELECT COUNT(*) FROM thread_votes')]);
    }

    public function testSearchEnginesLearnOfTheVotes(): void
    {
        $garden = $this->startThread($this->memberClient('Mira'), 'A forum for gardeners', 'Many of us have one.', self::SUGGESTIONS);
        $this->memberClient('Jonas')->postJson("/threads/{$garden}/vote", ['support' => '1'])->assertOk();
        $this->newClient()->get("/threads/{$garden}/a-forum-for-gardeners")->assertOk()
            ->assertSee('"interactionType":"https://schema.org/LikeAction","userInteractionCount":1');
    }

    public function testAdministratorsSetUpASuggestionForum(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/nodes/' . self::SUGGESTIONS . '/edit')->assertOk()->assertSee('name="forum_mode"')->assertSee('name="vote_limit"');
        $fields = ['title' => 'Wishes', 'parent_id' => '0', 'node_type' => 'forum', 'display_order' => '10', 'allow_posting' => '1', 'forum_mode' => 'suggestions', 'vote_limit' => '5', 'default_sort' => 'last_post'];
        $admin->post('/admin/nodes/create', $fields)->assertRedirect('/admin/nodes');
        // Most votes first, unless another order is chosen on purpose later on.
        $wishes = $this->row("SELECT * FROM nodes WHERE title = 'Wishes'") ?? [];
        self::assertSame(['suggestions', 5, 'votes'], [$wishes['forum_mode'], (int) $wishes['vote_limit'], $wishes['default_sort']]);

        $admin->post("/admin/nodes/{$wishes['id']}/edit", [...$fields, 'default_sort' => 'created', 'vote_limit' => '0'])->assertRedirect('/admin/nodes');
        self::assertSame(['created', 0], [$this->node((int) $wishes['id'])['default_sort'], (int) $this->node((int) $wishes['id'])['vote_limit']]);
        // An order by votes makes no sense where nobody votes.
        $admin->post("/admin/nodes/{$wishes['id']}/edit", [...$fields, 'default_sort' => 'votes', 'forum_mode' => 'discussions'])->assertRedirect('/admin/nodes');
        self::assertSame(['discussions', 'last_post'], [$this->node((int) $wishes['id'])['forum_mode'], $this->node((int) $wishes['id'])['default_sort']]);
        $admin->get('/admin/log')->assertOk()->assertSee('Kind of threads')->assertSee('Votes per member');
        $admin->post("/admin/nodes/{$wishes['id']}/edit", [...$fields, 'vote_limit' => '1001'])->assertRedirect("/admin/nodes/{$wishes['id']}/edit");
    }

    /**
     * @param array<string, string> $fields
     */
    private function answer(int $threadId, array $fields): void
    {
        $this->team ??= $this->adminClient();
        $this->team->post("/threads/{$threadId}/suggestion", $fields)->assertRedirect("/threads/{$threadId}/");
        $this->pass();
    }

    /**
     * @return array{0: string, 1: string, 2: int}
     */
    private function state(int $threadId): array
    {
        $thread = $this->thread($threadId);
        return [(string) $thread['thread_type'], (string) $thread['suggestion_status'], (int) $thread['vote_count']];
    }

    private function votes(int $threadId): int
    {
        return (int) $this->thread($threadId)['vote_count'];
    }

    /**
     * @return list<string>
     */
    private function supporters(int $threadId): array
    {
        return array_map(strval(...), static::$db->column('SELECT u.username FROM thread_votes v INNER JOIN users u ON u.id = v.user_id WHERE v.thread_id = ? ORDER BY u.username', [$threadId]));
    }

    /**
     * @return list<string> the kinds of alerts a member has
     */
    private function alerts(string $username): array
    {
        return array_map(strval(...), static::$db->column('SELECT a.alert_type FROM alerts a INNER JOIN users u ON u.id = a.user_id WHERE u.username = ? ORDER BY a.id', [$username]));
    }
}
