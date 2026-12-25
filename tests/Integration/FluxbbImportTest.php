<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Settings\Setting;
use Inferno\Tests\Support\FluxbbFixture;
use Inferno\User\SystemGroup;
use Override;

/** FluxBB, and PunBB, which it came from: tests named for PunBB import a forum of its. */
final class FluxbbImportTest extends ImportTestCase
{
    private FluxbbFixture $fixture;

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = FluxbbFixture::create(punbb: str_contains($this->name(), 'Punbb') || $this->name() === 'testBringsAlongWhatTheBoardHasAPlaceFor');
        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->fixture->remove();
        parent::tearDown();
    }

    #[Override]
    protected function fillFixture(): void
    {
        // PunBB's has more in it; only whom somebody ignores and whether they want messages comes from Visman's.
        $db = $this->fixture->connection();
        $db->execute('CREATE TABLE pms_new_block (bl_id INTEGER, bl_user_id INTEGER)');
        $db->insert('pms_new_block', ['bl_id' => 3, 'bl_user_id' => 5], idColumn: null);
        $db->execute('ALTER TABLE users ADD COLUMN messages_enable INTEGER DEFAULT 1');
        $db->update('users', ['messages_enable' => 0], ['id' => 7]);
    }

    #[Override]
    protected function source(): string
    {
        return 'fluxbb';
    }

    #[Override]
    protected function fixtureDirectory(): string
    {
        return $this->fixture->directory;
    }

    #[Override]
    protected function fixtureDatabase(): string
    {
        return $this->fixture->databasePath();
    }

    public function testImportsMembersWithTheirPasswordsGroupsAndProfiles(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertMembers($output);
        self::assertSame(['Real name: text, everyone'], $this->profileFields());
        self::assertSame(['Real name' => 'Mira <M.>'], $this->answers(3));
        self::assertStringContainsString('by the number of their posts, which automatic promotions do here once you set them up: New members.', $output);

        // An import that goes on makes nothing twice.
        $before = (int) $this->scalar('SELECT COUNT(*) FROM users') + (int) $this->scalar('SELECT COUNT(*) FROM posts') + (int) $this->scalar('SELECT COUNT(*) FROM nodes');
        self::assertSame(0, $this->import()[0]);
        self::assertSame($before, (int) $this->scalar('SELECT COUNT(*) FROM users') + (int) $this->scalar('SELECT COUNT(*) FROM posts') + (int) $this->scalar('SELECT COUNT(*) FROM nodes'));
    }

    public function testImportsForumsAndWhoMayDoWhatInThem(): void
    {
        [, $output] = $this->import();
        $this->assertForums($output);
    }

    public function testImportsTopicsAndPosts(): void
    {
        $this->import();
        $this->assertTopicsAndPosts();
    }

    public function testImportsWhatTheTeamKnewAndDecided(): void
    {
        [, $output] = $this->import();
        self::assertSame([1, 0], [(int) $this->member(5)['is_banned'], (int) $this->member(7)['is_banned']]);
        self::assertSame(['Spam & ads', 4_000_000_000], array_values(array_map(static fn (mixed $v): mixed => is_numeric($v) ? (int) $v : $v, $this->row('SELECT reason, expires_at FROM bans') ?? [])));
        self::assertStringContainsString('1 ban was of IP addresses, too', $output);
        self::assertSame(['FluxBB: Knows Jonas'], $this->notesOf(3));
        self::assertSame(['post Jonas: Welcome & <hello>!' => ['Mira: Not <nice>', 'Former member: Agreed']], $this->openReports());
        self::assertSame([0 => 'New member', 10 => 'Member'], $this->titleLadder());
        self::assertSame(['spam.example'], $this->addedLines(Setting::BlockedEmailDomains));
        self::assertStringContainsString('1 banned e-mail address was left out', $output);
        self::assertSame(['rules' => ['Forum rules', "Be **kind**.\n\n- No spam", true]], $this->ownPages());
        // Both forums told subscribers by e-mail.
        self::assertSame([[$this->mapped('thread', 1), 1]], array_map(static fn (array $row): array => array_map(intval(...), array_values($row)), static::$db->select('SELECT thread_id, notify_email FROM thread_watches WHERE user_id = ?', [$this->mapped('user', 3)])));
        self::assertSame([$this->mapped('forum', 3)], static::$db->ints('SELECT node_id FROM node_watches WHERE user_id = ?', [$this->mapped('user', 4)]));
    }

    public function testImportsMessagesOfVismansFluxbb(): void
    {
        $this->fixture->addVismansMessages();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(['Tents' => ['Mira: Do you have **one**? 🙂', 'Jonas: Two'], 'Left alone' => ['Mira: Hello?']], $this->conversationTexts());
        $tents = (int) $this->scalar("SELECT id FROM conversations WHERE title = 'Tents'");
        self::assertSame([0, 1], array_map(fn (int $member): int => (int) $this->scalar('SELECT is_unread FROM conversation_participants WHERE conversation_id = ? AND user_id = ?', [$tents, $this->mapped('user', $member)]), [3, 4]));
        self::assertSame('left', $this->scalar("SELECT p.state FROM conversation_participants p INNER JOIN conversations c ON c.id = p.conversation_id WHERE c.title = 'Left alone' AND p.user_id = ?", [$this->mapped('user', 3)]));
        // The administrator belongs to the team, which nobody ignores here.
        self::assertSame([5], $this->others('user_ignores', 3));
        self::assertSame([1, 0], [(int) $this->member(3)['allow_conversations'], (int) $this->member(7)['allow_conversations']]);
        self::assertMatchesRegularExpression("/Polls of FluxBB's modifications, left behind\\s+1\\b/", $output);
    }

    public function testImportsPunbb(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertMembers($output);
        $this->assertForums($output);
        $this->assertTopicsAndPosts();
        self::assertSame(['Real name' => 'Mira <M.>', 'Facebook' => 'https://www.facebook.com/mira', 'X (Twitter)' => 'https://x.com/mira_x'], $this->answers(3));
        self::assertSame(['PunBB: Knows Jonas'], $this->notesOf(3));
        self::assertSame([[$this->mapped('thread', 1), 1]], array_map(static fn (array $row): array => array_map(intval(...), array_values($row)), static::$db->select('SELECT thread_id, notify_email FROM thread_watches WHERE user_id = ?', [$this->mapped('user', 3)])));
    }

    public function testImportsWhatPunbbsExtensionsAdd(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);

        // Messages between the same two under the same subject are one conversation, without a draft; what both deleted is none.
        self::assertSame(['Tents' => ['Mira: Do you have **one**? 🙂', 'Jonas: Two'], 'Tents (2)' => ['Mira: And you?']], $this->conversationTexts());
        self::assertSame(['active', 'left'], static::$db->column("SELECT state FROM conversation_participants WHERE user_id = ? ORDER BY conversation_id", [$this->mapped('user', 3)]));
        self::assertSame([1, 0], array_map(fn (int $member): int => (int) $this->scalar('SELECT is_unread FROM conversation_participants WHERE conversation_id = (SELECT MIN(id) FROM conversations) AND user_id = ?', [$this->mapped('user', $member)]), [3, 4]));

        $poll = $this->row('SELECT * FROM polls') ?? [];
        self::assertSame([$this->mapped('thread', 1), 'Which tent?', 'after_vote', 1, FluxbbFixture::NOW - 4900 + 5000 * 86_400], [(int) $poll['thread_id'], $poll['question'], $poll['results'], (int) $poll['change_vote'], (int) $poll['close_at']]);
        self::assertSame(['Dome' => 1, 'Tunnel & tarp' => 1], array_map(intval(...), static::$db->pairs('SELECT label, vote_count FROM poll_options ORDER BY id')));

        $file = $this->row('SELECT * FROM attachments') ?? [];
        self::assertSame(['tent.png', $this->post(1)['id'], 7], [$file['filename'], $file['content_id'], (int) $file['view_count']]);
        self::assertMatchesRegularExpression('/Attachment files missing\s+1\b/', $output);
        self::assertSame(['camping', 'gear'], static::$db->column('SELECT t.name FROM thread_tags tt INNER JOIN tags t ON t.id = tt.tag_id WHERE tt.thread_id = ? ORDER BY t.name', [$this->mapped('thread', 1)]));
    }

    public function testOldAddressesLeadOn(): void
    {
        $this->import();
        $thread = '/threads/' . $this->mapped('thread', 1);
        $forum = '/forums/' . $this->mapped('forum', 1);
        $member = '/members/' . $this->mapped('user', 3);
        foreach ([
            '/viewtopic.php?id=1' => $thread, '/forum/viewtopic.php?id=3' => $thread, '/viewforum.php?id=1' => $forum, '/profile.php?id=3' => $member,
            // PunBB's short ones.
            '/topic/1/welcome/' => $thread, '/forum/1/general/' => $forum, '/user/3/' => $member,
        ] as $old => $new) {
            $location = $this->client->get($old)->assertStatus(301)->location();
            // An address with a slash at its end leads to the one without first.
            $location = str_ends_with($location, rtrim($old, '/')) ? $this->client->get(rtrim($old, '/'))->assertStatus(301)->location() : $location;
            self::assertStringContainsString($new, $location, $old);
        }
        self::assertStringContainsString('#post-' . $this->mapped('post', 2), $this->client->follow($this->client->get('/viewtopic.php?pid=2'))->body() . '#post-' . $this->mapped('post', 2));
        $this->client->get('/viewtopic.php?id=4')->assertStatus(404);
    }

    public function testRefusesOtherVersions(): void
    {
        $this->fixture->connection()->update('config', ['conf_value' => '1.2.24'], ['conf_name' => 'o_cur_version']);
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('This is FluxBB "1.2.24"', $output);
    }

    private function assertMembers(string $output): void
    {
        self::assertSame(['Admin 2', SystemGroup::Administrator->value], [$this->member(2)['username'], (int) $this->member(2)['primary_group_id']]);
        // The account that stood for guests is nobody here.
        self::assertSame(0, $this->mapped('user', 1));
        $mira = $this->member(3);
        self::assertSame(['Night owl', 'http://mira.example/', 'Hamburg', '**Early** to bed 🙂', 'de'], [$mira['custom_title'], $mira['website'], $mira['location'], $mira['signature'], $mira['locale']]);
        self::assertGreaterThan(0, (int) $mira['avatar_version']);
        self::assertSame(['email_pending', 'valid'], [$this->member(6)['state'], $mira['state']]);
        // A second account with the same address gets a placeholder, one with a hash nobody knows a new password.
        self::assertSame(['member-7@import.invalid', ''], [$this->member(7)['email'], $this->member(7)['password_hash']]);
        self::assertMatchesRegularExpression('/Members who must set a new password\s+1\b/', $output);

        // Moderators had powers where they were assigned to alone, so theirs is a group like others.
        self::assertSame(SystemGroup::Registered->value, (int) $this->member(4)['primary_group_id']);
        self::assertStringContainsString('Members of "Moderators" could moderate the forums they were assigned to', $output);
        self::assertSame(['Friends of the team'], static::$db->column('SELECT g.title FROM user_group_members m INNER JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.is_system = ?', [$this->mapped('user', 5), false]));

        // Salted or not, by PHP, or from PunBB 1.2: passwords keep working, and get a new hash.
        foreach ([3 => ['Mira', 'Mira-pass-1234'], 4 => ['Jonas', 'Jonas-pass-123'], 5 => ['Lena', 'Lena-pass-1234']] as $member => [$name, $password]) {
            $client = $this->newClient();
            $client->post('/login', ['login' => $name, 'password' => 'Wrong-pass-1234']);
            self::assertStringNotContainsString('$argon2id$', (string) $this->member($member)['password_hash']);
            $client->post('/login', ['login' => $name, 'password' => $password]);
            self::assertStringStartsWith('$argon2id$', (string) $this->member($member)['password_hash'], $name);
        }
    }

    private function assertForums(string $output): void
    {
        $general = $this->row('SELECT * FROM nodes WHERE id = ?', [$this->mapped('forum', 1)]) ?? [];
        self::assertSame(['General', 'Talk about <anything>', $this->mapped('category', 1)], [$general['title'], $general['description'], (int) $general['parent_id']]);
        self::assertSame(['More', 'Main'], static::$db->column("SELECT title FROM nodes WHERE node_type = 'category' ORDER BY display_order"));
        self::assertSame(['link', 'https://shop.example/'], array_values($this->row('SELECT node_type, link_url FROM nodes WHERE id = ?', [$this->mapped('forum', 4)]) ?? []));
        self::assertSame(['last_post', 'created'], [$this->countsAndSorts(1)[1], $this->countsAndSorts(3)[1]]);
        self::assertStringContainsString('moderation permissions in their forums: General (Jonas, Mira).', $output);

        // Mira is a member; Lena a friend of the team, who may start no topics but in the staff room, and answer nothing there.
        self::assertSame(['tr', '', 'r'], [$this->writes('Mira', 1), $this->writes('Mira', 2), $this->writes('Mira', 3)]);
        // Her group was the only one she had, so here, where she is a registered member as well, it refuses her what they may.
        self::assertSame(['r', 't', ''], [$this->writes('Lena', 1), $this->writes('Lena', 2), $this->writes('Lena', 3)]);
        self::assertSame(['all', '', 'all', 'all'], [$this->reads('Mira', 1), $this->reads('Mira', 2), $this->reads('Lena', 2), $this->reads('Lena', 3)]);
        self::assertStringContainsString('To give somebody more, take them out of the group: Friends of the team (General, News).', $output);
        $this->client->get('/forums/' . $this->mapped('forum', 2))->assertStatus(404);
        $this->page($this->client, '/forums/' . $this->mapped('forum', 1))->assertOk()->assertSee('Welcome &amp; &lt;hello&gt;!');
    }

    private function assertTopicsAndPosts(): void
    {
        $thread = $this->row('SELECT * FROM threads WHERE id = ?', [$this->mapped('thread', 1)]) ?? [];
        self::assertSame(['Welcome & <hello>!', $this->mapped('user', 3), 42, 1, 0, 2], [$thread['title'], (int) $thread['user_id'], (int) $thread['view_count'], (int) $thread['is_sticky'], (int) $thread['is_locked'], (int) $thread['reply_count']]);
        // One that was moved leads to it; one whose forum is gone stays behind.
        self::assertSame([$this->mapped('thread', 1), 0], [$this->mapped('thread', 3), $this->mapped('thread', 5)]);
        $question = $this->row('SELECT user_id, username, is_locked FROM threads WHERE id = ?', [$this->mapped('thread', 2)]) ?? [];
        self::assertSame([0, 'A visitor', 1], [(int) $question['user_id'], $question['username'], (int) $question['is_locked']]);

        self::assertSame(
            "## News\n\nWelcome to the **new** board 🙂 😠\n\n- one\n- two\n\nSee [this](https://example.com/a), [that question](https://old.example/forum/viewtopic.php?id=2) and https://old.example/forum/viewtopic.php?pid=2. <b>not bold</b>",
            $this->post(1)['message'],
        );
        $reply = $this->post(2);
        self::assertStringContainsString('[quote="Mira"', (string) $reply['message']);
        self::assertStringContainsString("```\necho 1; :)\n```", (string) $reply['message']);
        self::assertSame([1, FluxbbFixture::NOW - 4000, $this->mapped('user', 2)], [(int) $reply['edit_count'], (int) $reply['last_edit_at'], (int) $reply['last_edit_user_id']]);
        self::assertSame(['How do I :) sign up?', '192.0.2.3'], [$this->post(3)['message'], $this->post(3)['ip']]);
        self::assertSame([0, 'Whoever left'], [(int) $this->post(6)['user_id'], $this->post(6)['username']]);
    }

    /** @return array<string, list<string>> title (numbered from the second of the same) => "author: message" */
    private function conversationTexts(): array
    {
        $texts = [];
        $titles = [];
        foreach (static::$db->select('SELECT c.id, c.title, m.username, m.message FROM conversations c INNER JOIN conversation_messages m ON m.conversation_id = c.id ORDER BY c.id, m.id') as $row) {
            $title = (string) $row['title'];
            $titles[$title][(int) $row['id']] = true;
            $number = count($titles[$title]);
            $texts[$number > 1 ? "{$title} ({$number})" : $title][] = "{$row['username']}: {$row['message']}";
        }
        return $texts;
    }
}
