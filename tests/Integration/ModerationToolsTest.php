<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Settings\Settings;
use Time\Duration;

/**
 * Notices, the word filter, blocked e-mail domains and the spam cleaner.
 */
final class ModerationToolsTest extends ForumTestCase
{
    public function testNoticesReachTheChosenAudience(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/notices/create', ['title' => 'Hello guests', 'message' => 'Please **register** <script>x</script>', 'style' => 'info', 'audience' => 'guests', 'dismissible' => '1', 'active' => '1'])
            ->assertRedirect('/admin/notices');
        $admin->post('/admin/notices/create', ['message' => 'Moderator meeting tonight', 'style' => 'warning', 'audience' => 'members', 'group_ids' => [4], 'active' => '1'])
            ->assertRedirect('/admin/notices');
        $admin->post('/admin/notices/create', ['message' => 'Hidden draft', 'style' => 'info', 'audience' => 'all'])->assertRedirect();

        $guest = $this->newClient()->get('/')->assertOk();
        $guest->assertSee('Hello guests')->assertSee('<strong>register</strong>')->assertSee('&lt;script&gt;')->assertDontSee('Moderator meeting')->assertDontSee('Hidden draft');
        $this->memberClient('Mira')->get('/')->assertDontSee('Hello guests')->assertDontSee('Moderator meeting');

        $moderator = $this->memberClient('Jonas');
        $this->joinGroups($this->userId('Jonas'), 4);
        $moderator->get('/')->assertSee('Moderator meeting');
    }

    public function testVisitorsDismissNotices(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/notices/create', ['message' => 'Dismiss me', 'style' => 'info', 'audience' => 'all', 'dismissible' => '1', 'active' => '1']);
        $admin->post('/admin/notices/create', ['message' => 'Stays put', 'style' => 'danger', 'audience' => 'all', 'active' => '1']);
        [$dismissible, $permanent] = array_map(intval(...), static::$db->column('SELECT id FROM notices ORDER BY id'));

        $mira = $this->memberClient('Mira');
        $mira->post("/notices/{$dismissible}/dismiss", [], ['Referer' => 'http://localhost/members'])->assertRedirect('/members');
        $mira->post("/notices/{$permanent}/dismiss")->assertRedirect();
        $mira->get('/')->assertDontSee('Dismiss me')->assertSee('Stays put');

        $guest = $this->newClient();
        $guest->post("/notices/{$dismissible}/dismiss", [], ['Accept' => 'application/json'])->assertOk();
        $guest->get('/')->assertDontSee('Dismiss me');
        $this->newClient()->get('/')->assertSee('Dismiss me');

        // "Show again" brings it back for everyone.
        $admin->post("/admin/notices/{$dismissible}/edit", ['message' => 'Dismiss me', 'style' => 'info', 'audience' => 'all', 'dismissible' => '1', 'active' => '1', 'show_again' => '1'])->assertRedirect();
        $mira->get('/')->assertSee('Dismiss me');
        $this->memberClient('Ken')->get('/admin/notices')->assertStatus(403);
    }

    public function testNoticesForTheTeamAndForNewcomers(): void
    {
        $this->countersMayDrift = true; // sets a message count by hand
        $admin = $this->adminClient();
        $notice = static fn (array $fields): array => $fields + ['style' => 'info', 'active' => '1'];
        $admin->post('/admin/notices/create', $notice(['message' => 'Team meeting tonight', 'audience' => 'staff']))->assertRedirect('/admin/notices');
        $admin->post('/admin/notices/create', $notice(['message' => 'Welcome, new member', 'audience' => 'members', 'max_messages' => '3']))->assertRedirect('/admin/notices');
        $admin->post('/admin/notices/create', $notice(['message' => 'New here? Read the guide', 'audience' => 'all', 'max_messages' => '2']))->assertRedirect('/admin/notices');
        // Guests have no message count: a limit means nothing for them.
        $admin->post('/admin/notices/create', $notice(['message' => 'Please register', 'audience' => 'guests', 'max_messages' => '5']))->assertRedirect('/admin/notices');
        self::assertSame(['0', '3', '2', '0'], array_map(strval(...), static::$db->column('SELECT max_messages FROM notices ORDER BY id')));
        $admin->get('/admin/notices')->assertSee('The team')->assertSee('fewer than 3 messages')->assertSee('fewer than 2 messages');

        $mira = $this->memberClient('Mira');
        $mira->get('/')->assertSee('Welcome, new member')->assertSee('New here? Read the guide')->assertDontSee('Team meeting')->assertDontSee('Please register');
        $this->newClient()->get('/')->assertSee('New here? Read the guide')->assertSee('Please register')->assertDontSee('Welcome, new member')->assertDontSee('Team meeting');
        static::$db->update('users', ['message_count' => 2], ['username' => 'Mira']);
        $mira->get('/')->assertSee('Welcome, new member')->assertDontSee('New here? Read the guide');
        static::$db->update('users', ['message_count' => 3], ['username' => 'Mira']);
        $mira->get('/')->assertDontSee('Welcome, new member')->assertDontSee('New here? Read the guide');

        $admin->get('/')->assertSee('Team meeting tonight');
        $this->createMember('Jonas', 'Member-pass-5-x', 4);
        $jonas = $this->newClient();
        $jonas->login('Jonas', 'Member-pass-5-x')->assertRedirect('/');
        $jonas->get('/')->assertSee('Team meeting tonight');
    }

    public function testANoticeCanStayOnTheStartPage(): void
    {
        $admin = $this->adminClient();
        $fields = ['message' => 'Welcome to the board', 'style' => 'info', 'audience' => 'all', 'active' => '1'];
        $admin->post('/admin/notices/create', $fields + ['start_page_only' => '1'])->assertRedirect('/admin/notices');
        $id = (int) $this->scalar('SELECT id FROM notices');
        $admin->get('/admin/notices')->assertSee('only on the start page');
        self::assertMatchesRegularExpression('~name="start_page_only" value="1" checked~', $admin->get("/admin/notices/{$id}/edit")->body());

        $guest = $this->newClient();
        $guest->get('/')->assertSee('Welcome to the board');
        $guest->get('/members')->assertDontSee('Welcome to the board');
        $guest->get('/forums/' . self::GENERAL . '/general-discussion')->assertDontSee('Welcome to the board');

        $admin->post("/admin/notices/{$id}/edit", $fields)->assertRedirect('/admin/notices');
        self::assertStringContainsString('start_page_only', (string) $this->scalar("SELECT changes FROM admin_log WHERE action = 'notice_update' ORDER BY id DESC"));
        $guest->get('/members')->assertSee('Welcome to the board');
    }

    public function testNoticesComeAndGoOnTheirOwn(): void
    {
        $admin = $this->adminClient();
        $at = fn (int $offset): string => gmdate('Y-m-d\TH:i', $this->clock->timestamp() + $offset);
        $fields = ['message' => 'Maintenance on Sunday', 'style' => 'warning', 'audience' => 'all', 'active' => '1'];
        $refused = [
            [['starts_at' => $at(7200), 'ends_at' => $at(3600)], 'ends_at', 'The end must come after the start.'],
            [['starts_at' => '2027-02-30T10:00'], 'starts_at', 'Enter a date and a time.'],
            [['ends_at' => 'tomorrow'], 'ends_at', 'Enter a date and a time.'],
        ];
        foreach ($refused as [$times, $field, $error]) {
            $response = $admin->post('/admin/notices/create', $fields + $times, ['Referer' => 'http://localhost/admin/notices/create'])->assertRedirect('/admin/notices/create');
            $admin->follow($response)->assertSee('id="' . $field . '-error"')->assertSee($error);
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM notices'));

        $admin->post('/admin/notices/create', $fields + ['starts_at' => $at(3600), 'ends_at' => $at(7200)])->assertRedirect('/admin/notices');
        $id = (int) $this->scalar('SELECT id FROM notices');
        self::assertSame([$this->clock->timestamp() + 3600, $this->clock->timestamp() + 7200], array_map(intval(...), array_values($this->row('SELECT starts_at, ends_at FROM notices') ?? [])));
        $admin->get('/admin/notices')->assertSee('From ');
        $admin->get("/admin/notices/{$id}/edit")->assertSee('value="' . $at(3600) . '"')->assertSee('value="' . $at(7200) . '"')->assertSee('In your time zone (UTC)');
        $guest = $this->newClient();
        $guest->get('/')->assertDontSee('Maintenance on Sunday');

        $this->clock->advance(Duration::fromSeconds(3600));
        $guest->get('/')->assertSee('Maintenance on Sunday');
        $this->clock->advance(Duration::fromSeconds(3600));
        $guest->get('/')->assertDontSee('Maintenance on Sunday');
        $admin = $this->adminClient();
        $admin->get('/admin/notices')->assertSee('Ended');

        // Times are logged as the board's clock has them; clearing them shows the notice again.
        $admin->post("/admin/notices/{$id}/edit", $fields)->assertRedirect('/admin/notices');
        $changes = (string) $this->scalar("SELECT changes FROM admin_log WHERE action = 'notice_update' ORDER BY id DESC");
        self::assertStringContainsString('shown_until', $changes);
        self::assertStringContainsString(gmdate('Y-m-d H:i', $this->clock->timestamp()) . ' UTC', $changes);
        $guest->get('/')->assertSee('Maintenance on Sunday');
    }

    public function testFilteredWordsHoldMessagesForApproval(): void
    {
        $this->settings(['filtered_words' => "casino\ncrypto*\nass"]);
        $mira = $this->memberClient('Mira');

        $thread = $this->startThread($mira, 'Earn with Cryptocurrency', 'Easy money');
        self::assertSame('moderated', $this->thread($thread)['state']);

        $clean = $this->startThread($mira, 'A classic question', 'Which class should I take?');
        self::assertSame('visible', $this->thread($clean)['state'], 'Whole words only: "class" is not "ass".');
        $reply = $this->reply($mira, $clean, 'Visit my CASINO');
        self::assertSame('moderated', $this->scalar('SELECT state FROM posts WHERE id = ?', [$reply]));

        $staff = $this->startThread($this->adminClient(), 'Casino night at the meetup', 'Staff are not filtered');
        self::assertSame('visible', $this->thread($staff)['state']);
    }

    public function testFilteredWordsCanBeRefused(): void
    {
        $this->settings(['filtered_words' => 'casino', 'filtered_words_action' => 'reject']);
        $mira = $this->memberClient('Mira');

        $mira->postJson('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Best casino', 'message' => 'Hi'])->assertStatus(422);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM threads'));
        $json = $mira->postJson('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Fine title', 'message' => 'Hi', 'prefix_id' => '0']);
        $thread = (int) $this->scalar('SELECT id FROM threads');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM threads'), (string) $json->body());

        // Edits are refused whatever the action.
        $this->settings(['filtered_words_action' => 'moderate']);
        $this->pass();
        $post = (int) $this->thread($thread)['first_post_id'];
        $edit = $mira->postJson("/posts/{$post}/edit", ['message' => 'Now with casino'])->assertStatus(422)->json();
        self::assertStringContainsString('“casino”', (string) $edit['error']);
    }

    public function testBlockedEmailDomainsCannotBeUsed(): void
    {
        $this->settings(['blocked_email_domains' => "spam.example\n*.junk.test"]);

        foreach (['someone@spam.example', 'someone@mail.junk.test', 'someone@junk.test'] as $i => $email) {
            $this->register("Blocked{$i}", $email)->assertRedirect('/register');
        }
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM users'));
        $this->register('Allowed', 'someone@notjunk.test')->assertRedirect('/');

        $mira = $this->memberClient('Mira');
        $mira->post('/account/security/email', ['email' => 'mira@spam.example', 'current_password' => 'Member-pass-4-x'])->assertRedirect('/account/security');
        self::assertSame('mira@example.test', $this->scalar("SELECT email FROM users WHERE username = 'Mira'"));
    }

    public function testModeratorsCleanUpSpamAccounts(): void
    {
        $mira = $this->memberClient('Mira');
        $honest = $this->startThread($mira, 'Honest thread', 'Real content');
        $spammer = $this->memberClient('Spammy');
        static::$db->update('users', ['email' => 'spammy@spam.example', 'signature' => 'Buy now', 'website' => 'https://spam.example'], ['id' => $this->userId('Spammy')]);
        $first = $this->startThread($spammer, 'Cheap watches', 'Buy buy buy');
        $second = $this->startThread($spammer, 'Cheap bags', 'Buy buy buy');
        $reply = $this->reply($spammer, $honest, 'Buy watches here');
        $idea = $this->startThread($mira, 'Dark mode', 'Please.', self::SUGGESTIONS);
        $spammer->postJson("/threads/{$idea}/vote", ['support' => '1'])->assertOk();
        $admin = $this->adminClient();

        $form = $admin->get('/mod/spam/' . $this->userId('Spammy'))->assertOk();
        $form->assertSee('Delete their 2 threads and 1 reply')->assertSee('Block new registrations from spam.example');

        $admin->follow($admin->post('/mod/spam/' . $this->userId('Spammy'), ['ban' => '1', 'remove_content' => '1', 'clear_profile' => '1', 'block_domain' => '1'])->assertRedirect('/members/'))
            ->assertSee('Cleaned up: 2 threads and 1 reply deleted, 1 vote withdrawn.');
        self::assertSame(0, (int) $this->thread($idea)['vote_count']);

        $user = $this->row('SELECT is_banned, signature, website FROM users WHERE username = ?', ['Spammy']) ?? [];
        self::assertSame([1, '', ''], [(int) $user['is_banned'], $user['signature'], $user['website']]);
        self::assertSame(['deleted', 'deleted'], [$this->thread($first)['state'], $this->thread($second)['state']]);
        self::assertSame('deleted', $this->scalar('SELECT state FROM posts WHERE id = ?', [$reply]));
        self::assertSame('visible', $this->thread($honest)['state']);
        self::assertSame(0, (int) $this->thread($honest)['reply_count']);
        self::assertSame('spam.example', $this->app()->container->get(Settings::class)->string(\Inferno\Settings\Setting::BlockedEmailDomains));
        self::assertSame(['member_spam_clean'], static::$db->column("SELECT action FROM moderation_log WHERE action = 'member_spam_clean'"));

        // Moderators can undo a mistake.
        $admin->post("/threads/{$first}/moderate", ['action' => 'restore'])->assertRedirect();
        self::assertSame('visible', $this->thread($first)['state']);
    }

    public function testRepliesInTheSpammersOwnThreadsGoAndComeBackWithTheThread(): void
    {
        $spammer = $this->memberClient('Spammy');
        $thread = $this->startThread($spammer, 'Cheap watches', 'Buy buy buy');
        $own = $this->reply($spammer, $thread, 'Still cheap');
        $admin = $this->adminClient();
        $id = $this->userId('Spammy');

        $admin->get("/mod/spam/{$id}")->assertOk()->assertSee('Delete their 1 thread and 0 replies');
        $admin->post("/mod/spam/{$id}", ['ban' => '1', 'remove_content' => '1'])->assertRedirect();
        self::assertSame('deleted', $this->thread($thread)['state']);
        self::assertSame(0, (int) $this->scalar('SELECT message_count FROM users WHERE id = ?', [$id]));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action = 'post_delete'"));

        $admin->post("/threads/{$thread}/moderate", ['action' => 'restore'])->assertRedirect();
        self::assertSame('visible', $this->scalar('SELECT state FROM posts WHERE id = ?', [$own]));
        self::assertSame(2, (int) $this->scalar('SELECT message_count FROM users WHERE id = ?', [$id]));
    }

    public function testTheSpamCleanerSparesStaffAndEstablishedMembers(): void
    {
        $this->settings(['spam_cleaner_max_messages' => 1]);
        $regular = $this->memberClient('Regular');
        $this->startThread($regular, 'One');
        $this->startThread($regular, 'Two');
        $admin = $this->adminClient();

        $admin->get('/mod/spam/' . $this->userId('Regular'))->assertOk()->assertSee('more than 1 message')->assertDontSee('name="ban"');
        $admin->post('/mod/spam/' . $this->userId('Regular'), ['ban' => '1', 'remove_content' => '1'])->assertStatus(403);
        $admin->post('/mod/spam/1', ['ban' => '1'])->assertStatus(403);
        $this->memberClient('Mira')->post('/mod/spam/' . $this->userId('Regular'), ['ban' => '1'])->assertStatus(403);

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM bans'));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM threads WHERE state = 'deleted'"));
    }

    /**
     * @param array<string, string|int|bool> $values
     */
    private function settings(array $values): void
    {
        $this->app()->container->get(Settings::class)->save($values);
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }

    private function register(string $username, string $email): \Inferno\Tests\Support\TestResponse
    {
        $client = $this->newClient();
        $page = $client->get('/register')->assertOk();
        $this->clock->advance(Duration::fromSeconds(10));
        return $client->post('/register', [
            ...$this->registrationFields($page), 'username' => $username, 'email' => $email,
            'password' => 'A-good-passphrase-7', 'password_confirmation' => 'A-good-passphrase-7', 'website' => '',
        ]);
    }
}
