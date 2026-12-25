<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\Connection;
use Inferno\Import\Invision\InvisionImporter;
use Inferno\Settings\Setting;
use Inferno\Tests\Support\InvisionFixture;
use Inferno\Tests\Support\TestDatabase;
use Inferno\User\SystemGroup;
use Override;

/** Invision Community 4, and IP.Board 3: tests named for version 3 import a forum of its. */
final class InvisionImportTest extends ImportTestCase
{
    private InvisionFixture $fixture;
    /** @var list<string>|null where the forum's database is, when not in the fixture's file */
    private ?array $source = null;

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = InvisionFixture::create(first: str_contains($this->name(), 'Version3'));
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
    }

    #[Override]
    protected function source(): string
    {
        return 'invision';
    }

    #[Override]
    protected function sourceOptions(): array
    {
        return [...$this->source ?? parent::sourceOptions(), '--prefix=ibf_'];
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
        self::assertStringNotContainsString('stayed behind, since', $output);
        $this->assertMembers($output);
        self::assertSame([[2, 'Google', '10293847', 1_800_000_000, 0]], $this->signInAccounts());
        self::assertStringContainsString('Facebook (1)', $output);
        self::assertSame([$this->mapped('user', 2)], static::$db->ints('SELECT inviter_user_id FROM invited_members WHERE user_id = ?', [$this->mapped('user', 3)]));
        self::assertSame([2], $this->others('member_follows', 3));
        self::assertSame(['de', 'en'], [$this->member(3)['locale'], $this->member(2)['locale']]);
        self::assertSame('Europe/Berlin', $this->member(2)['timezone']);
        self::assertStringContainsString('have none here: Björn, Eddie.', $output);

        // An import that goes on makes nothing twice.
        $before = $this->counts();
        self::assertSame(0, $this->import()[0]);
        self::assertSame($before, $this->counts());
    }

    public function testClubsAreGroupsWithForumsOfTheirOwn(): void
    {
        [, $output] = $this->import();
        self::assertSame(['request', [2], [10], [6]], $this->groupRoles(InvisionImporter::CLUB + 1));
        self::assertSame(['Lake club', 'For the **lake**'], array_values($this->row('SELECT title, description FROM user_groups WHERE id = ?', [$this->mapped('group', InvisionImporter::CLUB + 1)]) ?? []));
        self::assertSame(['Lake club', 'category'], array_values($this->row('SELECT p.title, p.node_type FROM nodes n INNER JOIN nodes p ON p.id = n.parent_id WHERE n.id = ?', [$this->mapped('forum', 10)]) ?? []));
        // Whoever is in it reads and writes there, nobody else sees it, though the list said "everybody".
        self::assertSame([['all', 'tr'], ['all', 'tr'], ['', ''], ['', '']], array_map(fn (string $name): array => [$this->reads($name, 10), $this->writes($name, 10)], ['Mira', 'Björn', 'Rita', 'Late']));
        self::assertSame(['', 'all'], [$this->reads('Moe', 10), $this->reads('Ada', 10)]);
        self::assertMatchesRegularExpression('/Clubs that waited for approval, left behind\s+1\b/', $output);
    }

    public function testProfilesOnlyMembersSawAreFieldsForMembers(): void
    {
        $this->fixture->connection()->update('ibf_core_groups', ['g_mem_info' => 0], ['g_id' => 2]);
        [, $output] = $this->import();
        $member = $this->member(2);
        self::assertSame(['', '', 0], [$member['website'], $member['location'], (int) $member['birth_day']]);
        self::assertSame(['Location: text, members', 'Website URL: url, members'], array_slice($this->profileFields(), 0, 2));
        self::assertSame(['Lake & hills', 'http://mira.example/'], array_slice(array_values($this->answers(2)), 0, 2));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM profile_posts') + (int) $this->scalar('SELECT COUNT(*) FROM username_changes'));
        self::assertMatchesRegularExpression('/Status updates on profiles not everybody could see, left behind\s+3\b/', $output);
    }

    public function testImportsForumsAndWhoMayDoWhatInThem(): void
    {
        [, $output] = $this->import();
        $this->assertForums($output);
    }

    public function testNobodyMayDoMoreThanBefore(): void
    {
        [, $output] = $this->import();
        // Readers could not write, and did not even see where members applied.
        self::assertSame([['all', ''], ['all', ''], ['', '']], array_map(fn (int $forum): array => [$this->reads('Rita', $forum), $this->writes('Rita', $forum)], [2, 3, 6]));
        self::assertStringContainsString('take them out of the group: Readers (General, News, Applications, Questions).', $output);
    }

    public function testImportsTopicsAndPosts(): void
    {
        $this->import();
        $this->assertTopicsAndPosts();
        self::assertSame(['👍' => 1, '😂' => 1], $this->reactionsTo(1));
        self::assertSame([[$this->mapped('user', 2), 'Mira', 'Wellcome'], [$this->mapped('user', 2), 'Mira', 'Welcome']], array_map(
            static fn (array $row): array => [(int) $row['user_id'], (string) $row['username'], (string) $row['message']],
            static::$db->select('SELECT user_id, username, message FROM post_revisions WHERE post_id = ? ORDER BY created_at, id', [$this->mapped('post', 1)]),
        ));
        self::assertSame([1, [$this->mapped('user', 3)]], [(int) $this->post(12)['vote_count'], static::$db->ints('SELECT user_id FROM post_votes WHERE post_id = ?', [$this->mapped('post', 12)])]);
        // A picture somebody quoted is one of their post's, too.
        $copy = $this->row("SELECT id, filename FROM attachments WHERE content_type = 'post' AND content_id = ?", [$this->mapped('post', 17)]) ?? [];
        self::assertSame(["[quote=\"Mira\" post={$this->mapped('post', 1)}]\n[attach=" . ($copy['id'] ?? '') . "]\n[/quote]\n\nAfloat", 'tent.png'], [$this->post(17)['message'], $copy['filename'] ?? '']);
        self::assertStringContainsString('/attachments/' . ($copy['id'] ?? '?'), (string) $this->post(17)['message_html']);
        // From the archive.
        self::assertSame(['Once', 'Upon a time'], static::$db->column('SELECT message FROM posts WHERE thread_id = ? ORDER BY position', [$this->mapped('thread', 9)]));
        self::assertSame([$this->mapped('thread', 12), InvisionFixture::NOW - 50], array_values(array_map(intval(...), $this->row('SELECT thread_id, featured_at FROM featured_threads') ?? [])));
    }

    public function testWhatIsToAppearLaterDoes(): void
    {
        $this->import();
        self::assertSame(
            ['To come', 'Soon more', InvisionFixture::NOW + 86_400 * 1200],
            array_values(array_map(static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value, $this->row('SELECT title, message, publish_at FROM scheduled_threads') ?? [])),
        );
        self::assertSame(0, $this->mapped('thread', 10));
    }

    public function testNobodyLearnsWhoWroteWithoutTheirName(): void
    {
        $this->import();
        self::assertSame([0, 'Anonymous'], [(int) $this->threadRow(11, 'user_id')['user_id'], $this->threadRow(11, 'username')['username']]);
        $post = $this->post(16);
        self::assertSame([0, 'Anonymous', ''], [(int) $post['user_id'], $post['username'], $post['ip']]);
        // The same number of another application's is not meant.
        self::assertSame($this->mapped('user', 3), (int) $this->post(2)['user_id']);
    }

    public function testImportsConversationsAndStatusUpdates(): void
    {
        [, $output] = $this->import();
        $this->assertConversationsAndStatusUpdates($output);
    }

    public function testImportsWhatTheTeamKnewAndDecided(): void
    {
        [, $output] = $this->import();
        $this->assertTeam($output);
        self::assertSame(['post Björn: Welcome & hello' => ['Mira: Rude', 'Reader: Me too']], $this->openReports());
    }

    public function testImportsVersion3(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringNotContainsString('stayed behind, since', $output);
        $this->assertMembers($output);
        $this->assertForums($output);
        $this->assertTopicsAndPosts();
        $this->assertConversationsAndStatusUpdates($output);
        $this->assertTeam($output);
        self::assertSame([['👍' => 2], []], [$this->reactionsTo(1), $this->reactionsTo(2)]);
        self::assertMatchesRegularExpression('/Votes against posts, left out\s+1\b/', $output);
        self::assertStringContainsString('have none here: everybody in "Editors", Björn.', $output);
        // Somebody with permissions of their own had those, not their groups'.
        self::assertSame(['', ''], [$this->reads('Quiet', 2), $this->writes('Quiet', 2)]);
        self::assertSame(['Quarantine'], $this->groupsOf(12));

        $before = $this->counts();
        self::assertSame(0, $this->import()[0]);
        self::assertSame($before, $this->counts());
    }

    public function testOldAddressesLeadOn(): void
    {
        $this->import();
        [$thread, $post, $forum, $member, $club, $file] = [
            '/threads/' . $this->mapped('thread', 6), '/posts/' . $this->mapped('post', 12), '/forums/' . $this->mapped('forum', 2), '/members/' . $this->mapped('user', 2),
            '/groups/' . $this->mapped('group', InvisionImporter::CLUB + 1), '/attachments/' . $this->mapped('attachment', 21),
        ];
        foreach ([
            '/topic/6-how-do-i-pitch-it/' => $thread, '/topic/6-how-do-i-pitch-it/page/2/' => $thread, '/forum/topic/6-how-do-i-pitch-it/' => $thread, '/index.php?/topic/6-how-do-i-pitch-it/' => $thread, '/index.php/topic/6-how-do-i-pitch-it/' => $thread,
            '/index.php?showtopic=6' => $thread, '/forum/index.php?showtopic=6&st=20' => $thread, '/topic/6-how-do-i-pitch-it/?do=findComment&comment=12' => $post, '/index.php?/topic/6-how/?do=findComment&comment=12' => $post,
            '/index.php?showtopic=6&view=findpost&p=12' => $post, '/index.php?app=forums&module=forums&section=findpost&pid=12' => $post, '/topic/6-how/page__view__findpost__p__12' => $post,
            '/forum/2-general/' => $forum, '/index.php?/forum/2-general/' => $forum, '/index.php?showforum=2' => $forum, '/profile/2-mira/' => $member, '/index.php?/profile/2-mira/' => $member, '/user/2-mira/' => $member, '/index.php?showuser=2' => $member,
            '/clubs/1-lake-club/' => $club, '/applications/core/interface/file/attachment.php?id=21' => $file, '/index.php?app=core&module=attach&section=attach&attach_id=21' => $file,
            '/tags/First%20steps/' => '/tags/' . $this->scalar("SELECT id FROM tags WHERE name = 'First steps'"),
        ] as $old => $new) {
            $location = $this->client->get($old)->assertStatus(301)->location();
            // An address with a slash at its end leads to the one without first.
            $location = str_contains($location, $new) ? $location : $this->client->get((string) preg_replace('~^https?://[^/]+~', '', $location))->assertStatus(301)->location();
            self::assertMatchesRegularExpression('~' . preg_quote($new, '~') . '(?:[/?#]|$)~', $location, $old);
        }
        // What is hidden here is not confirmed.
        foreach (['/topic/3-hidden', '/topic/999-nothing', '/topic/12-boats-out', '/forum/10-boats', '/profile/999-nobody'] as $hidden) {
            $this->client->get($hidden)->assertStatus(404);
        }
    }

    /** Invision runs on MySQL and MariaDB alone. */
    public function testImportsFromMariadb(): void
    {
        $this->importsFromMariadb();
        self::assertSame(['Once', 'Upon a time'], static::$db->column('SELECT message FROM posts WHERE thread_id = ? ORDER BY position', [$this->mapped('thread', 9)]));
        self::assertSame(['request', [2], [10], [6]], $this->groupRoles(InvisionImporter::CLUB + 1));
        self::assertCount(2, static::$db->select('SELECT id FROM post_revisions WHERE post_id = ?', [$this->mapped('post', 1)]));
    }

    public function testImportsVersion3FromMariadb(): void
    {
        $this->importsFromMariadb();
    }

    private function importsFromMariadb(): void
    {
        if (TestDatabase::engine() !== 'mysql') {
            self::markTestSkipped('The import from MariaDB runs with INFERNO_TEST_DB=mysql.');
        }
        // Invision's tables beside the board's, written outside the test's transaction for the import to see them.
        $credentials = TestDatabase::credentials();
        $invision = Connection::fromConfig(['driver' => 'mysql', ...$credentials]);
        try {
            $this->fixture->write($invision);
            $this->source = ['--db=mysql', "--db-host={$credentials['host']}", "--db-port={$credentials['port']}", "--db-name={$credentials['database']}", "--db-user={$credentials['username']}", "--db-pass={$credentials['password']}"];
            [$code, $output] = $this->import();
            self::assertSame(0, $code, $output);
            self::assertStringNotContainsString('stayed behind, since', $output);
            $this->assertMembers($output);
            $this->assertForums($output);
            $this->assertTopicsAndPosts();
            $this->assertConversationsAndStatusUpdates($output);
            $this->assertTeam($output);
        } finally {
            $this->fixture->drop($invision);
        }
    }

    public function testSaysWhatItIsLessSureOf(): void
    {
        $db = $this->fixture->connection();
        $db->update('ibf_core_applications', ['app_version' => '5.0.9'], ['app_directory' => 'core']);
        $db->update('ibf_core_permission_index', ['perm_4' => ',3,m12,'], ['perm_id' => 3]);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('This is Invision Community 5.0.9, whose tables the import knows less well', $output);
        self::assertStringContainsString('Single members could do more in these forums, which was not carried over; give them to a group these members are in: News.', $output);
    }

    public function testRefusesWhatIsOlder(): void
    {
        $db = $this->fixture->connection();
        foreach (['core_members' => 'members', 'forums_topics' => 'topics'] as $table => $older) {
            $db->execute("ALTER TABLE ibf_{$table} RENAME TO ibf_{$older}");
        }
        $db->execute('ALTER TABLE ibf_members RENAME COLUMN member_group_id TO mgroup');
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('This is IP.Board 2 or older', $output);
    }

    /** What this import knows of Invision's tables, it knows from other tools: a column may be called otherwise. */
    public function testGoesOnWithoutWhatItCannotRead(): void
    {
        $this->fixture->connection()->execute('ALTER TABLE ibf_core_members_warn_logs RENAME COLUMN wl_note_mods TO wl_notes');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Warnings: this stayed behind, since the old forum keeps it in another way than the import knows. There is no "wl_note_mods".', $output);

        $this->fixture->connection()->execute('ALTER TABLE ibf_core_members_warn_logs RENAME COLUMN wl_notes TO wl_note_mods');
        self::assertSame(0, $this->import()[0]);
        self::assertCount(1, $this->warningsOf(3));
    }

    private function assertMembers(string $output): void
    {
        $member = $this->member(2);
        self::assertSame(['Mira', 'member2@old.example', 'Camper & cook', 'http://mira.example/', 'Lake & hills', 1, 'See **you**'], [
            $member['username'], $member['email'], $member['custom_title'], $member['website'], $member['location'], (int) $member['avatar_version'] > 0 ? 1 : 0, $member['signature'],
        ]);
        self::assertSame('I camp.', $member['about']);
        self::assertSame([[14, 7, 1990], [0, 0, 0]], [$this->birthday(2), $this->birthday(3)]);
        self::assertSame([['members', 1], ['nobody', 0]], array_map(fn (int $id): array => [$this->member($id)['profile_posts_from'], (int) $this->member($id)['allow_conversations']], [2, 3]));
        self::assertSame(['Friends & family'], array_values(array_diff($this->groupsOf(2), ['Lake club'])));
        self::assertSame(
            [SystemGroup::Administrator->value, SystemGroup::Registered->value, SystemGroup::Moderator->value, SystemGroup::Registered->value],
            array_map(fn (int $id): int => (int) $this->member($id)['primary_group_id'], [1, 5, 6, 7]),
        );
        self::assertSame(['valid', 'email_pending', 'moderated'], array_map(fn (int $id): string => (string) $this->member($id)['state'], [3, 8, 9]));
        self::assertSame('admin', $this->scalar('SELECT style FROM user_groups WHERE id = ?', [$this->mapped('group', 7)]));
        self::assertSame(['Miriam > Mira'], $this->formerNames());
        self::assertSame([[4], []], [$this->others('user_ignores', 2), $this->others('user_ignores', 3)]);

        // The password of version 3, with characters it changed before it hashed them, and that of version 4.
        foreach ([2 => 'Mira', 3 => 'Björn'] as $name) {
            $this->newClient()->login($name, InvisionFixture::PASSWORD);
        }
        self::assertMatchesRegularExpression('/Members who must set a new password\s+(?:9|10)\b/', $output);

        self::assertMatchesRegularExpression('/Accounts without a name or an e-mail address, left behind\s+1\b/', $output);
        $fields = $this->profileFields();
        self::assertSame(['Tent: choice, everyone, required' . ($this->fixture->first ? '' : ', in posts') . ' [Dome|Tunnel & more]', 'Notes: textarea, everyone', 'Team only: text, staff'], array_slice($fields, 0, 3));
        $answers = $this->answers(2);
        self::assertSame(['Tunnel & more', 'Pays late', '1985-06-06'], [$answers['Tent'], $answers['Team only'], $answers['Born']]);
        self::assertMatchesRegularExpression("/^Two\n+lines$/", $answers['Notes']);
        self::assertSame($this->fixture->first, !isset($answers['Skype']));
    }

    private function assertForums(string $output): void
    {
        $forum = $this->row('SELECT * FROM nodes WHERE id = ?', [$this->mapped('forum', 2)]) ?? [];
        self::assertSame(['General', 'All & nothing', "## Be kind\n\nNo **spam**", $this->mapped('forum', 1)], [$forum['title'], $forum['description'], $forum['rules'], (int) $forum['parent_id']]);
        self::assertSame([[true, 'created'], [false, 'last_post']], [$this->countsAndSorts(2), $this->countsAndSorts(3)]);
        self::assertSame(['category', 'link', 'https://shop.example/'], [
            $this->scalar('SELECT node_type FROM nodes WHERE id = ?', [$this->mapped('forum', 1)]), ...array_values($this->row('SELECT node_type, link_url FROM nodes WHERE id = ?', [$this->mapped('forum', 5)]) ?? []),
        ]);
        // General; news members answer; the team's; applications; behind a password; questions that wait; for old hands.
        $rights = fn (string $name): array => array_map(fn (int $forum): string => $this->reads($name, $forum) . ':' . $this->writes($name, $forum), [2, 3, 4, 6, 7, 8, 9]);
        self::assertSame(['all:tr', 'all:r?', ':', 'own:tr', ':', 'all:t?r', ':'], $rights('Björn'));
        self::assertSame(['all:tr', 'all:r', ':', 'own:tr', 'all:tr', 'all:tr', ':'], $rights('Mira'));
        self::assertSame(['all:tr', 'all:tr', 'all:tr'], array_slice($rights('Moe'), 0, 3));
        self::assertSame(['all:tr', 'all:tr', 'all:tr', 'all:tr', 'all:tr', 'all:tr', 'all:tr'], $rights('Ada'));
        self::assertStringContainsString('until you allow others: Behind a password.', $output);
        self::assertStringContainsString('until you allow others: Old hands.', $output);
        $guest = $this->newClient();
        $guest->get('/forums/' . $this->mapped('forum', 2) . '/general')->assertOk();
        $guest->get('/forums/' . $this->mapped('forum', 6) . '/applications')->assertStatus(404);

        $macro = $this->row('SELECT * FROM mod_macros') ?? [];
        self::assertSame(['Finish', ['sticky' => false, 'reply' => 'Done **here**', 'locked' => true]], [$macro['title'], json_decode((string) $macro['steps'], true)]);
        self::assertStringContainsString('Moderator tool "Mark" was left out', $output);
        self::assertSame([[2, 1, 0], [3, 1, 1]], $this->watches('thread'));
        self::assertSame([[2, 2, 1, 'thread']], $this->watches('node'));
    }

    private function assertTopicsAndPosts(): void
    {
        $numbers = static fn (array $row): array => array_values(array_map(static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value, $row));
        self::assertSame(['Welcome & hello', $this->mapped('user', 2), 42, 1, 0, 2, 'visible'], $numbers($this->threadRow(1, 'title, user_id, view_count, is_sticky, is_locked, reply_count, state')));
        self::assertSame([0, 'A visitor', 1], $numbers($this->threadRow(2, 'user_id, username, is_locked')));
        self::assertSame(['deleted', 'moderated', 0], [$this->threadRow(3, 'state')['state'], $this->threadRow(4, 'state')['state'], $this->mapped('thread', 5)]);
        self::assertSame([['question', $this->mapped('post', 12)], ['Help', 'neutral', $this->mapped('forum', 8)]], [
            $numbers($this->threadRow(6, 'thread_type, solution_post_id')),
            $numbers($this->row('SELECT p.title, p.style, n.node_id FROM threads t INNER JOIN thread_prefixes p ON p.id = t.prefix_id INNER JOIN node_prefixes n ON n.prefix_id = p.id WHERE t.id = ?', [$this->mapped('thread', 6)]) ?? []),
        ]);
        self::assertSame([[1, 'First steps']], array_map(fn (array $row): array => [(int) $row['old_id'], (string) $row['name']], static::$db->select("SELECT m.old_id, g.name FROM thread_tags t INNER JOIN tags g ON g.id = t.tag_id INNER JOIN import_map m ON m.new_id = t.thread_id AND m.content_type = 'thread'")));
        // What was to happen by itself still does.
        self::assertSame(
            [[2, 'unlock', InvisionFixture::NOW + 86_400 * 1209], [7, 'lock', InvisionFixture::NOW + 86_400 * 1207]],
            array_map(static fn (array $row): array => [(int) $row['old_id'], (string) $row['action'], (int) $row['run_at']], static::$db->select("SELECT m.old_id, s.action, s.run_at FROM thread_schedules s INNER JOIN import_map m ON m.new_id = s.thread_id AND m.content_type = 'thread' ORDER BY m.old_id")),
        );
        self::assertSame(
            [[3, 'Ada', InvisionFixture::NOW - 790, 'Off & gone']],
            array_map(static fn (array $row): array => [(int) $row['old_id'], (string) $row['username'], (int) $row['deleted_at'], (string) $row['reason']], static::$db->select(
                "SELECT m.old_id, u.username, d.deleted_at, d.reason FROM deletion_log d INNER JOIN import_map m ON m.new_id = d.content_id AND m.content_type = 'thread' INNER JOIN users u ON u.id = d.user_id WHERE d.content_type = 'thread'",
            )),
        );

        $file = $this->mapped('attachment', 21);
        $first = $this->post(1);
        self::assertSame("Welcome to the **new** board 🙂 :camp:\n\n- one\n- two\n\n[attach={$file}]\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ", $first['message']);
        self::assertSame([1, InvisionFixture::NOW - 950, $this->mapped('user', 1), '192.0.2.7'], $numbers([$first['edit_count'], $first['last_edit_at'], $first['last_edit_user_id'], $first['ip']]));
        self::assertSame(['tent.png', $first['id'], 7], array_values($this->row('SELECT filename, content_id, view_count FROM attachments WHERE id = ?', [$file]) ?? []));
        $link = $this->fixture->first ? 'index.php?showtopic=6' : 'topic/6-how/';
        self::assertSame(
            '[quote="Mira" post=' . $first['id'] . "]\nWelcome\n[/quote]\n\nThank you, " . ($this->fixture->first ? '' : '@Mira, ') . "see [the question](https://old.example/forum/{$link})",
            $this->post(2)['message'],
        );
        // The last is hidden with its topic, and seen again with it.
        self::assertSame(['moderated', 'deleted', 'visible', 'visible'], array_map(fn (int $post): string => (string) $this->post($post)['state'], [3, 4, 5, 7]));
        self::assertSame([0, 'Passer-by'], [(int) $this->post(5)['user_id'], $this->post(5)['username']]);

        // The first question of the poll; it says for both versions who chose what.
        $poll = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$this->mapped('thread', 1)]) ?? [];
        self::assertSame(['Best tent & why', 0, $this->fixture->first ? 0 : InvisionFixture::NOW - 700], $numbers([$poll['question'], $poll['max_choices'], $poll['close_at']]));
        self::assertSame(['Dome' => 2, 'Tunnel' => 1, 'None' => 0], array_map(intval(...), static::$db->pairs('SELECT label, vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$this->mapped('thread', 1)])));
    }

    private function assertConversationsAndStatusUpdates(string $output): void
    {
        $id = $this->mapped('conversation', 1);
        self::assertSame(['Trip & tent', 1], [$this->scalar('SELECT title FROM conversations WHERE id = ?', [$id]), (int) $this->scalar('SELECT COUNT(*) FROM conversations')]);
        self::assertSame(['Coming?', "Yes [attach={$this->mapped('attachment', 22)}]"], static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY created_at', [$id]));
        self::assertSame('plan.txt', $this->conversationFile($id)['filename']);
        self::assertSame(['Trips'], static::$db->column('SELECT f.title FROM conversation_participants p INNER JOIN conversation_folders f ON f.id = p.folder_id WHERE p.conversation_id = ? AND p.user_id = ?', [$id, $this->mapped('user', 2)]));
        self::assertSame([['Mira', 'At the lake'], ['Björn', 'Me too']], array_map(static fn (array $row): array => [(string) $row['username'], (string) $row['message']], static::$db->select('SELECT username, message FROM profile_posts ORDER BY created_at')));
        self::assertMatchesRegularExpression('/Replies to status updates, left behind\s+1\b/', $output);
    }

    private function assertTeam(string $output): void
    {
        self::assertSame([[4, 0], [10, InvisionFixture::NOW + 86_400 * 1200], [11, 0]], array_map(static fn (array $row): array => [(int) $row['old_id'], (int) $row['expires_at']], static::$db->select("SELECT m.old_id, b.expires_at FROM bans b INNER JOIN import_map m ON m.new_id = b.user_id AND m.content_type = 'user' ORDER BY m.old_id")));
        self::assertSame([[0, ''], null], [$this->holdOf(5), $this->holdOf(6)]);
        self::assertSame([['reason' => 'Spamming', 'by' => 'Ada', 'about' => 'Welcome & hello', 'message' => 'Stop it', 'note' => "In Invision it counted 3 points.\nSecond time"]], $this->warningsOf(3));
        self::assertSame('Former member', $this->warningsOf(4)[0]['by']);
        self::assertSame([0 => 'Newbie', 30 => 'Regular'], $this->titleLadder());
        self::assertSame([['Boss'], ['spam.example']], [$this->addedLines(Setting::ReservedUsernames), $this->addedLines(Setting::BlockedEmailDomains)]);
        self::assertStringContainsString('2 warnings came along', $output);
    }

    /** @return list<string> the groups of the forum's own a member is in */
    private function groupsOf(int $oldId): array
    {
        return array_map(strval(...), static::$db->column('SELECT g.title FROM user_group_members m INNER JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.is_system = ? ORDER BY g.title', [$this->mapped('user', $oldId), false]));
    }
}
