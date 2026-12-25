<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\Connection;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionValue;
use Inferno\Tests\Support\FlarumFixture;
use Inferno\Tests\Support\TestDatabase;
use Inferno\User\SystemGroup;
use Override;

final class FlarumImportTest extends ImportTestCase
{
    private FlarumFixture $fixture;
    /** @var list<string> */
    private array $source = [];

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = FlarumFixture::create();
        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        $this->fixture->remove();
    }

    #[Override]
    protected function fillFixture(): void
    {
        $this->fixture->connection()->execute("UPDATE polls SET end_date = '2090-01-01 00:00:00'");
    }

    #[Override]
    protected function source(): string
    {
        return 'flarum';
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

    #[Override]
    protected function sourceOptions(): array
    {
        return $this->source !== [] ? $this->source : parent::sourceOptions();
    }

    public function testImportsMembersWithTheirPasswordsGroupsAndProfiles(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Import complete.', $output);

        // The administrator's old account is their account here.
        self::assertSame(1, $this->mapped('user', 1));
        self::assertStringContainsString('Member "admin" is the board\'s existing account with the same e-mail address.', $output);
        $this->assertMembers($output);

        // Flarum's passwords keep working and are replaced by the board's own hash on sign-in.
        $this->newClient()->login('jane_doe', 'Jane-pass-1234')->assertRedirect('/');
        self::assertStringStartsWith('$argon2id$', $this->member(2)['password_hash']);
        $this->newClient()->login('max', 'Jane-pass-1234')->assertRedirect('/login');
    }

    public function testImportsPrimaryTagsAsForumsAndWhoMaySeeThem(): void
    {
        [, $output] = $this->import();
        $this->assertForums();

        // Discussions in Help that the restricted tag "Internal" hid from most are in a forum below Help, for those who saw them.
        self::assertStringContainsString('Discussions in "Help" whose other tags let fewer groups see them are in the forum "Internal" below it, which only those groups may see.', $output);
        [$team, $lounge, $internal] = [$this->mapped('forum', 3), $this->mapped('forum', 4), $this->forumTitled('Internal')];
        $this->page($this->client, '/forums/' . $this->mapped('forum', 1))->assertOk()->assertSee('Which PHP version?');
        foreach ([$team, $lounge, $internal] as $forum) {
            $this->page($this->client, '/forums/' . $forum)->assertStatus(404);
        }

        $this->createMember('Reader');
        $reader = $this->newClient();
        $reader->login('Reader', 'Member-password-1')->assertRedirect('/');
        $this->page($reader, '/forums/' . $this->forumTitled('Discussions without a tag'))->assertOk()->assertSee('Untagged thoughts');
        foreach ([$team, $lounge, $internal] as $forum) {
            $this->page($reader, '/forums/' . $forum)->assertStatus(404);
        }
        // Supporters see their lounge; moderators the team's forum and what was tagged "Internal".
        $max = $this->newClient();
        $max->login('max', 'Max-pass-1234')->assertRedirect('/');
        $this->page($max, '/forums/' . $lounge)->assertOk()->assertSee('Lounge chat');
        $this->page($max, '/forums/' . $team)->assertStatus(404);
        $this->page($max, '/forums/' . $internal)->assertStatus(404);
        $moderator = $this->newClient();
        $moderator->login('moderator', 'Mod-pass-1234')->assertRedirect('/');
        $this->page($moderator, '/forums/' . $team)->assertOk()->assertSee('Team meeting');
        $this->page($moderator, '/forums/' . $internal)->assertOk()->assertSee('Internal bug');
        $this->page($moderator, '/forums/' . $lounge)->assertStatus(404);
    }

    public function testImportsWhoMayWriteUnderEachTag(): void
    {
        self::assertSame(0, $this->import()[0]);
        $this->createMember('Reader');
        // General, Announcements below it, the team's tag, the supporters' lounge.
        self::assertSame(['tr', 'r', '', ''], array_map(fn (int $tag): string => $this->writes('Reader', $tag), [1, 5, 3, 4]));
        self::assertSame(['tr', 'r', '', 'tr'], array_map(fn (int $tag): string => $this->writes('max', $tag), [1, 5, 3, 4]));
        self::assertSame(['tr', 'tr', 'tr', ''], array_map(fn (int $tag): string => $this->writes('moderator', $tag), [1, 5, 3, 4]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM nodes WHERE moderate_threads = ? OR moderate_replies = ?', [true, true]));
        // What was tagged "Internal" besides Help: moderators saw it and replied, and could start nothing with that tag.
        $internal = $this->forumTitled('Internal');
        $allowed = fn (Permission $permission): int => (int) $this->scalar(
            'SELECT COUNT(*) FROM permission_entries WHERE node_id = ? AND group_id = ? AND permission = ? AND value = ?',
            [$internal, SystemGroup::Moderator->value, $permission->value, PermissionValue::Allow->value],
        );
        self::assertSame([1, 0, 1], array_map($allowed, [Permission::ViewNode, Permission::PostThread, Permission::PostReply]));
    }

    public function testWhatWaitedForApprovalDoesSoHere(): void
    {
        $db = $this->fixture->connection();
        $db->insert('settings', ['key' => 'extensions_enabled', 'value' => '["flarum-tags","flarum-approval"]'], idColumn: null);
        foreach ([[3, 'discussion.replyWithoutApproval'], [4, 'discussion.startWithoutApproval'], [3, 'tag5.discussion.replyWithoutApproval'], [4, 'tag5.discussion.startWithoutApproval']] as [$group, $permission]) {
            $db->insert('group_permission', ['group_id' => $group, 'permission' => $permission], idColumn: null);
        }
        self::assertSame(0, $this->import()[0]);
        $this->createMember('Reader');
        self::assertSame(['t?r', 'r'], [$this->writes('Reader', 1), $this->writes('Reader', 5)]);
        self::assertSame(['tr', 'tr'], [$this->writes('moderator', 1), $this->writes('moderator', 5)]);
    }

    public function testImportsDiscussionsAndPostsWithFilesMentionsAndFormatting(): void
    {
        [, $output] = $this->import();
        $this->assertDiscussionsAndPosts();

        // fof/upload's files that were stored with Flarum are attachments; a file quoted in another post is that post's too.
        $files = fn (int $post): array => static::$db->select("SELECT * FROM attachments WHERE content_type = 'post' AND content_id = ? ORDER BY id", [$this->post($post)['id']]);
        self::assertSame(['diagram.png'], array_column($files(1), 'filename'));
        self::assertSame(['shot.png'], array_column($files(2), 'filename'));
        self::assertSame(['manual.pdf'], array_column($files(4), 'filename'));
        self::assertSame(['shot.png'], array_column($files(7), 'filename'));
        self::assertSame([1, 1], [(int) $this->post(1)['attach_count'], (int) $this->post(7)['attach_count']]);
        // And one in a private discussion.
        self::assertSame(5, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
        foreach (static::$db->select('SELECT storage_key FROM attachments') as $file) {
            self::assertFileExists($this->fixture->directory . '/target/storage/attachments/' . $file['storage_key']);
        }
        self::assertSame(
            "### Read this first\n\nHello @jane_doe and \\@Mods! 🙂 This is **bold**, *italic* and red. A secret: ||the cake||.\n\n"
            . "- Be kind\n- Read the [rules](https://example.com/rules)\n\n```php\necho 'hi';\n```\n\n[quote]\nQuoted words.\n[/quote]\n\n"
            . '[attach=' . $files(1)[0]['id'] . ']',
            $this->post(1)['message'],
        );
        self::assertSame('Thanks! [attach=' . $files(2)[0]['id'] . '] and ![](https://i.imgur.example/abc.png)', $this->post(2)['message']);
        self::assertSame('[@jane\_doe](/posts/' . $this->post(3)['id'] . ') Use the packages. See [attach=' . $files(4)[0]['id'] . ']', $this->post(4)['message']);
        self::assertSame(
            "[quote]\n[@max](/posts/" . $this->post(2)['id'] . ') Thanks! [attach=' . $files(7)[0]['id'] . "]\n[/quote]\n\nNice screenshot.",
            $this->post(7)['message'],
        );
        // A file that is gone stays a link to where it was.
        self::assertSame('Broken: ![](https://flarum.example/assets/files/2024-03-01/missing.png)', $this->post(18)['message']);
        self::assertMatchesRegularExpression('/Attachment files missing\s+1/', $output);

        $this->page($this->client, '/threads/' . $this->mapped('thread', 1))->assertOk()
            ->assertSee('Read this first')->assertSee('the cake')->assertSee('diagram.png');
        $this->page($this->client, '/threads/' . $this->mapped('thread', 6))->assertOk()->assertSee('Former member');
    }

    public function testImportsPollsReactionsConversationsSuspensionsAndFollows(): void
    {
        [, $output] = $this->import();
        $this->assertPollsReactionsAndFollows();
        $this->assertPrivateDiscussion();
        self::assertStringContainsString('Reactions the board has no emoji for were left out: tada, fas fa-star.', $output);
        self::assertStringContainsString('Private discussions sent to a group now have the members of that group as participants.', $output);

        // fof/polls before 2.0 kept settings in columns; votes could always be changed and results shown.
        $poll = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$this->mapped('thread', 10)]) ?? [];
        self::assertSame([1, 'always'], [(int) $poll['change_vote'], $poll['results']]);
    }

    public function testImportsFlarum2(): void
    {
        $this->fixture->remove();
        $this->fixture = FlarumFixture::create(v2: true);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertMembers($output);
        $this->assertForums();
        $this->assertDiscussionsAndPosts();
        $this->assertPollsReactionsAndFollows();
        $this->assertFlarum2($output);
    }

    public function testOldAddressesLeadToWhatWasImported(): void
    {
        self::assertSame(0, $this->import()[0]);
        $moved = fn (string $uri): string => $this->client->get($uri)->assertStatus(301)->location();
        $thread = $moved('/d/2');
        self::assertStringStartsWith('/threads/' . $this->mapped('thread', 2), $thread);
        $member = $moved('/u/jane_doe');
        self::assertStringStartsWith('/members/' . $this->mapped('user', 2), $member);
        $forum = $moved('/t/help');
        self::assertStringStartsWith('/forums/' . $this->mapped('forum', 2), $forum);
        $tag = (int) $this->scalar("SELECT id FROM tags WHERE name = 'php'");

        foreach ([
            '/d/2-how-do-i-install-php' => $thread, '/d/2-how-do-i-install-php/1' => $thread, '/forum/d/2-how-do-i-install-php' => $thread,
            '/d/2-how-do-i-install-php/2' => '/posts/' . $this->post(4)['id'], '/forum/d/2/5' => '/posts/' . $this->post(7)['id'],
            '/u/JANE_DOE' => $member, '/u/jane_doe/discussions' => $member, '/forum/u/jane_doe' => $member, '/forum/u/jane_doe/discussions' => $member,
            '/t/HELP' => $forum, '/forum/t/help' => $forum, '/t/php' => "/tags/{$tag}/php",
        ] as $old => $new) {
            self::assertSame($new, $moved($old), $old);
        }

        // What was not imported, or what a guest may not see, is not found: a restricted tag's name included.
        foreach (['/d/3', '/d/9-private-chat', '/d/999', '/d/abc', '/d/2/4', '/t/team', '/t/internal', '/t/nothing', '/u/nobody', '/u/admin%2F..'] as $uri) {
            $this->client->get($uri)->assertStatus(404);
        }
        $moderator = $this->newClient();
        $moderator->login('moderator', 'Mod-pass-1234')->assertRedirect('/');
        self::assertStringStartsWith('/tags/', $moderator->get('/t/internal')->assertStatus(301)->location());
        self::assertStringStartsWith('/forums/' . $this->mapped('forum', 3), $moderator->get('/t/team')->assertStatus(301)->location());
    }

    public function testRunningTheImportAgainContinuesWithoutDuplicates(): void
    {
        self::assertSame(0, $this->import()[0]);
        $tables = ['users', 'user_groups', 'user_group_members', 'auth_providers', 'user_identities', 'nodes', 'threads', 'posts', 'attachments', 'polls', 'poll_votes', 'conversations',
            'conversation_messages', 'conversation_participants', 'bans', 'thread_watches', 'node_watches', 'node_ignores', 'tag_watches', 'post_reactions',
            'deletion_log', 'tags', 'thread_tags', 'import_names'];
        $before = array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables);

        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(array_combine($tables, $before), array_combine($tables, array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables)));
    }

    public function testWithoutFlarumsDirectoryFilesStayLinks(): void
    {
        [$code, $output] = $this->import(['--path=']);
        self::assertSame(0, $code, $output);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
        self::assertSame(0, (int) $this->member(2)['avatar_version']);
        self::assertStringContainsString("Avatars were not imported: give Flarum's directory (--path) to bring them over.", $output);
        self::assertStringContainsString("Files of fof/upload were not imported: give Flarum's directory (--path) to bring them over.", $output);
        self::assertStringEndsWith("\n\n![](https://flarum.example/assets/files/2024-01-15/diagram.png)", $this->post(1)['message']);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM conversation_messages WHERE message = 'Hi Jane! See [manual.pdf](https://flarum.example/assets/files/2024-01-16/manual.pdf)'"));
        self::assertSame(
            '[@jane\_doe](/posts/' . $this->post(3)['id'] . ') Use the packages. See [manual.pdf](https://flarum.example/assets/files/2024-01-16/manual.pdf)',
            $this->post(4)['message'],
        );
        self::assertSame('Thanks! ![shot](https://flarum.example/assets/files/2024-02-01/shot.png) and ![](https://i.imgur.example/abc.png)', $this->post(2)['message']);
    }

    public function testRefusesWhatIsNotAFlarumForum(): void
    {
        $flarum = $this->fixture->connection();
        $flarum->execute('UPDATE settings SET value = ? WHERE "key" = ?', ['0.1.0-beta.16', 'version']);
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('This is Flarum "0.1.0-beta.16"; the importer reads Flarum 1 and 2 (update a beta version to 1.0 first).', $output);

        $flarum->execute('DROP TABLE group_permission');
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('group_permission', $output);

        [$code, $output] = $this->import(['--prefix=forum_']);
        self::assertSame(1, $code);
        self::assertStringContainsString('These tables are missing (is the table prefix "forum_" right?): forum_settings, forum_users,', $output);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM import_map'));
    }

    public function testImportsFromMariadb(): void
    {
        if (TestDatabase::engine() !== 'mysql') {
            self::markTestSkipped('The import from MariaDB runs with INFERNO_TEST_DB=mysql.');
        }
        // Flarum's tables, with a prefix beside the board's, written outside the test's transaction for the import to see them.
        $credentials = TestDatabase::credentials();
        $flarum = Connection::fromConfig(['driver' => 'mysql', ...$credentials]);
        try {
            $this->fixture->write($flarum, 'flarum_');
            $this->source = ['--db=mysql', "--db-host={$credentials['host']}", "--db-port={$credentials['port']}", "--db-name={$credentials['database']}",
                "--db-user={$credentials['username']}", "--db-pass={$credentials['password']}", '--prefix=flarum_'];

            [$code, $output] = $this->import();
            self::assertSame(0, $code, $output);
            $this->assertMembers($output);
            $this->assertForums();
            $this->assertDiscussionsAndPosts();
            $this->assertPollsReactionsAndFollows();
            $this->assertPrivateDiscussion();
        } finally {
            $this->fixture->drop($flarum, 'flarum_');
        }
    }

    public function testImportsFlarum2FromPostgresql(): void
    {
        if (TestDatabase::engine() !== 'pgsql') {
            self::markTestSkipped('The import from PostgreSQL runs with INFERNO_TEST_DB=pgsql.');
        }
        $this->fixture->remove();
        $this->fixture = FlarumFixture::create(v2: true);
        $credentials = TestDatabase::credentials();
        $flarum = Connection::fromConfig(['driver' => 'pgsql', ...$credentials]);
        try {
            $this->fixture->write($flarum, 'flarum_');
            $this->source = ['--db=pgsql', "--db-host={$credentials['host']}", "--db-port={$credentials['port']}", "--db-name={$credentials['database']}",
                "--db-user={$credentials['username']}", "--db-pass={$credentials['password']}", '--prefix=flarum_'];

            [$code, $output] = $this->import();
            self::assertSame(0, $code, $output);
            $this->assertMembers($output);
            $this->assertForums();
            $this->assertDiscussionsAndPosts();
            $this->assertPollsReactionsAndFollows();
            $this->assertFlarum2($output);
        } finally {
            $this->fixture->drop($flarum, 'flarum_');
        }
    }

    private function assertMembers(string $output): void
    {
        self::assertSame(['Shop: url, everyone', 'Tent: choice, everyone, required, in posts [Dome|Tunnel]', 'Vegetarian: choice, everyone [Yes|No]', 'Motto: text, everyone'], $this->profileFields());
        self::assertSame(['Shop' => 'https://shop.example/jane', 'Tent' => 'Tunnel', 'Vegetarian' => 'Yes'], $this->answers(2));
        self::assertSame([['Vegetarian' => 'No', 'Motto' => 'Early to bed'], [3]], [$this->answers(3), $this->others('user_ignores', 2)]);
        self::assertSame([
            ['reason' => 'Please be kind.', 'by' => 'moderator', 'about' => 'Welcome to the forum', 'note' => "In Flarum it counted 2 points.\nSecond time"],
            ['reason' => 'Never mind', 'by' => 'Former member', 'state' => 'withdrawn by Admin'],
        ], $this->warningsOf(3));
        self::assertSame(['moderator: Knows Jane'], $this->notesOf(3));
        self::assertSame('Cheers, **Jane**', $this->member(2)['signature']);
        self::assertSame(['created', 'last_post'], [$this->countsAndSorts(2)[1], $this->countsAndSorts(1)[1]]);
        self::assertSame(['legal' => ['Legal notice', 'Who **we** are', true], 'our-rules' => ['Rules', "## Be kind\n\n*Always*.", true], 'legal-2' => ['For supporters', 'Thanks', false]], $this->ownPages());
        self::assertSame(['post max: Welcome to the forum' => ['jane_doe: Off-topic', 'moderator: See the picture']], $this->openReports());


        $jane = $this->member(2);
        self::assertSame(['jane_doe', 'jane@old.example', 'de', 'valid', 'Hi, I am Jane.'], [$jane['username'], $jane['email'], $jane['locale'], $jane['state'], $jane['about']]);
        self::assertSame([0, 1, 1, FlarumFixture::NOW - 800_000, FlarumFixture::NOW - 1_000], [
            (int) $jane['show_online'], (int) $jane['avatar_version'], (int) $jane['allow_conversations'], (int) $jane['created_at'], (int) $jane['last_activity_at'],
        ]);
        self::assertFileExists($this->fixture->directory . '/target/public/data/avatars/0/' . $jane['id'] . '-lg.webp');
        self::assertStringContainsString('1 members had a display name (nickname) in Flarum; here they go by their username.', $output);

        // Flarum's own groups are the board's; others come over with their members.
        self::assertSame(6, (int) $this->scalar('SELECT COUNT(*) FROM user_groups'));
        $supporters = (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Supporters'");
        // Administrators fill groups in Flarum; a hidden one is seen by its members alone.
        self::assertSame(['internal', 'private'], [$this->groupRoles(5)[0], $this->groupRoles(6)[0]]);
        $max = $this->member(3);
        self::assertSame([SystemGroup::Registered->value, 'Max from Berlin'], [(int) $max['primary_group_id'], $max['about']]);
        self::assertSame([$supporters], array_map(intval(...), static::$db->column('SELECT group_id FROM user_group_members WHERE user_id = ?', [$max['id']])));
        self::assertSame(SystemGroup::Moderator->value, (int) $this->member(4)['primary_group_id']);

        // Accounts at GitHub and Discord go on working once an administrator has set these services up.
        self::assertSame([
            [2, 'GitHub', '5839201', FlarumFixture::NOW - 790_000, FlarumFixture::NOW - 1_000],
            [3, 'Discord', '80351110224678912', FlarumFixture::NOW - 690_000, FlarumFixture::NOW - 2_000],
        ], $this->signInAccounts());
        self::assertSame([['Discord', 'discord', 'https://discord.com'], ['GitHub', 'github', 'https://github.com']], $this->providersToSetUp());
        self::assertStringContainsString('Members keep the accounts they signed in with: GitHub (1), Discord (1).', $output);
        self::assertStringContainsString('Members also signed in with twitter (2); these connections could not come over.', $output);
        // Whoever used the administrator's address in the old forum must not get into the administrator's account with theirs.
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM user_identities WHERE user_id = 1 OR subject = '666'"));
        self::assertMatchesRegularExpression('/Accounts at other services that could not be connected\s+3/', $output);

        // A member waiting to confirm their address waits here too; a suspension still running is a ban until it ends.
        $lurker = $this->member(5);
        self::assertSame(['email_pending', 0, 0, 1], [$lurker['state'], (int) $lurker['avatar_version'], (int) $lurker['allow_conversations'], (int) $lurker['is_banned']]);
        $ban = $this->row('SELECT reason, expires_at FROM bans WHERE user_id = ?', [$lurker['id']]) ?? [];
        self::assertSame(['Spam links', 1_893_456_000], [$ban['reason'], (int) $ban['expires_at']]);
        // A suspension that has ended is none; one "indefinitely" is a ban without end.
        self::assertSame([0, ''], [(int) $this->member(6)['is_banned'], $this->member(6)['password_hash']]);
        self::assertSame(0, (int) $this->scalar('SELECT expires_at FROM bans WHERE user_id = ?', [$this->mapped('user', 7)]));
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM bans'));
        self::assertMatchesRegularExpression('/Members who must set a new password\s+1/', $output);
        self::assertSame($this->mapped('user', 2), (int) $this->scalar("SELECT new_id FROM import_names WHERE source = 'flarum' AND content_type = 'user' AND old_name = 'jane_doe'"));
    }

    private function assertForums(): void
    {
        $forums = [];
        foreach (static::$db->select('SELECT id, node_type, title, parent_id FROM nodes ORDER BY display_order, id') as $node) {
            $parent = (int) $node['parent_id'];
            $forums[] = $node['node_type'] . ':' . $node['title'] . ($parent > 0 ? ' < ' . $this->scalar('SELECT title FROM nodes WHERE id = ?', [$parent]) : '');
        }
        self::assertSame([
            'forum:General', 'forum:Announcements < General', 'forum:Help', 'forum:Team', 'forum:Supporters Lounge',
            'forum:Internal < Help', 'forum:Discussions without a tag',
        ], $forums);
        self::assertSame('Talk about anything.', $this->node($this->mapped('forum', 1))['description']);
    }

    private function assertDiscussionsAndPosts(): void
    {
        self::assertSame([9, 15], [(int) $this->scalar('SELECT COUNT(*) FROM threads'), (int) $this->scalar('SELECT COUNT(*) FROM posts')]);
        // A discussion goes into its primary tag's forum (a child tag's rather than its parent's).
        $welcome = $this->thread($this->mapped('thread', 1));
        self::assertSame(['Welcome to the forum', $this->mapped('forum', 5), 42, 1, 1, 2], [
            $welcome['title'], (int) $welcome['node_id'], (int) $welcome['view_count'], (int) $welcome['is_sticky'], (int) $welcome['is_locked'], (int) $welcome['reply_count'],
        ]);
        // Discussions with a tag of fof/best-answer are questions, solved by their best answer.
        $question = $this->thread($this->mapped('thread', 2));
        self::assertSame([$this->mapped('forum', 2), 'question', (int) $this->post(4)['id'], 2], [
            (int) $question['node_id'], $question['thread_type'], (int) $question['solution_post_id'], (int) $question['reply_count'],
        ]);
        self::assertSame(1, (int) $this->member(3)['solution_count']);
        self::assertSame(['Bug report', 'php'], $this->tagsOf(2));
        $internal = $this->thread($this->mapped('thread', 5));
        self::assertSame([$this->forumTitled('Internal'), 'question', ['Internal']], [(int) $internal['node_id'], $internal['thread_type'], $this->tagsOf(5)]);
        self::assertSame(['php'], $this->tagsOf(10));
        self::assertSame(2, (int) $this->scalar("SELECT use_count FROM tags WHERE name = 'php'"));

        $orphan = $this->thread($this->mapped('thread', 6));
        self::assertSame([0, 'Former member', $this->forumTitled('Discussions without a tag')], [(int) $orphan['user_id'], $orphan['username'], (int) $orphan['node_id']]);
        $removed = $this->thread($this->mapped('thread', 7));
        self::assertSame(['deleted', $this->mapped('user', 4), FlarumFixture::NOW - 350_000], [
            $removed['state'],
            (int) $this->scalar("SELECT user_id FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$removed['id']]),
            (int) $this->scalar("SELECT deleted_at FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$removed['id']]),
        ]);
        self::assertSame('moderated', $this->thread($this->mapped('thread', 8))['state']);
        // A private discussion is a conversation, not a thread; an event ("renamed") is no post.
        self::assertSame([0, 0, 0], [$this->mapped('thread', 9), $this->mapped('post', 5), $this->mapped('post', 14)]);

        $first = $this->post(3);
        self::assertSame(['How do I install PHP 8.6? #php', '192.0.2.3', FlarumFixture::NOW - 500_000], [$first['message'], $first['ip'], (int) $first['created_at']]);
        $hidden = $this->post(6);
        self::assertSame(['deleted', $this->mapped('user', 4)], [$hidden['state'], (int) $this->scalar("SELECT user_id FROM deletion_log WHERE content_type = 'post' AND content_id = ?", [$hidden['id']])]);
        $edited = $this->post(7);
        self::assertSame([1, $this->mapped('user', 2), FlarumFixture::NOW - 440_000, '192.0.2.7'], [
            (int) $edited['edit_count'], (int) $edited['last_edit_user_id'], (int) $edited['last_edit_at'], $edited['ip'],
        ]);
        self::assertSame([0, 'Former member'], [(int) $this->post(11)['user_id'], $this->post(11)['username']]);
        // The first waits with its thread, the other by itself.
        self::assertSame(['visible', 'moderated'], [$this->post(13)['state'], $this->post(17)['state']]);
        self::assertStringContainsString('<blockquote', $edited['message_html']);
    }

    private function assertPollsReactionsAndFollows(): void
    {
        $versions = $this->mapped('thread', 10);
        $poll = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$versions]) ?? [];
        self::assertSame(['Which version do you use?', 2, 2, 0], [$poll['question'], (int) $poll['max_choices'], (int) $poll['voter_count'], (int) $poll['close_at']]);
        self::assertSame([['8.5', 1], ['8.6', 2], ['Not sure', 0]], array_map(
            static fn (array $row): array => [$row['label'], (int) $row['vote_count']],
            static::$db->select('SELECT label, vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$versions]),
        ));

        // Likes are the board's first reaction (not for one's own post); fof/reactions where the board has the emoji (😆 is its 😂).
        // (By title: MariaDB tells emoji apart from text, not from each other.)
        [$like, $love, $haha] = array_map(
            fn (string $title): int => (int) $this->scalar('SELECT id FROM reactions WHERE title = ?', [$title]),
            ['Like', 'Love', 'Haha'],
        );
        $post = fn (int $old): int => (int) $this->post($old)['id'];
        $user = fn (int $old): int => $this->mapped('user', $old);
        $expected = [
            "{$post(1)}:{$user(3)}:{$like}", "{$post(1)}:{$user(2)}:{$like}", "{$post(4)}:{$user(2)}:{$like}", "{$post(4)}:{$user(4)}:{$like}",
            "{$post(3)}:{$user(3)}:{$love}", "{$post(2)}:{$user(1)}:{$haha}",
        ];
        $reactions = array_map(
            static fn (array $row): string => "{$row['post_id']}:{$row['user_id']}:{$row['reaction_id']}",
            static::$db->select('SELECT post_id, user_id, reaction_id FROM post_reactions'),
        );
        sort($expected);
        sort($reactions);
        self::assertSame($expected, $reactions);

        // Followed discussions notify by e-mail unless the member turned that off; a followed primary tag is a watched forum,
        // another tag a followed tag; ignoring (no alerts) is not carried over, a hidden primary tag is an ignored forum.
        $watches = array_map(
            static fn (array $row): string => "{$row['user_id']}:{$row['thread_id']}:{$row['notify_email']}",
            static::$db->select('SELECT user_id, thread_id, notify_email FROM thread_watches ORDER BY user_id'),
        );
        self::assertSame(["{$user(2)}:{$this->mapped('thread', 2)}:0", "{$user(3)}:{$this->mapped('thread', 1)}:1"], $watches);
        self::assertSame([[$this->mapped('forum', 1), 1]], array_map(
            static fn (array $row): array => [(int) $row['node_id'], (int) $row['notify_email']],
            static::$db->select('SELECT node_id, notify_email FROM node_watches WHERE user_id = ?', [$user(2)]),
        ));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM node_watches'));
        self::assertSame(['php'], static::$db->column('SELECT t.name FROM tag_watches w INNER JOIN tags t ON t.id = w.tag_id WHERE w.user_id = ?', [$user(3)]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM tag_watches'));
        self::assertSame(
            ["{$user(3)}:{$this->mapped('forum', 2)}"],
            array_map(static fn (array $row): string => "{$row['user_id']}:{$row['node_id']}", static::$db->select('SELECT user_id, node_id FROM node_ignores')),
        );
    }

    /** fof/byobu's private discussion: a conversation among its members, the moderators it was sent to, and one who left. */
    private function assertPrivateDiscussion(): void
    {
        $conversation = $this->row('SELECT * FROM conversations WHERE id = ?', [$this->mapped('conversation', 9)]) ?? [];
        self::assertSame(['Private chat', $this->mapped('user', 2), 1], [$conversation['title'], (int) $conversation['starter_user_id'], (int) $conversation['reply_count']]);
        $manual = $this->conversationFile((int) $conversation['id']);
        self::assertSame('manual.pdf', $manual['filename']);
        self::assertSame(
            ['Hi Max, a private word.', 'Hi Jane! See [attach=' . $manual['id'] . ']'],
            static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY id', [$conversation['id']]),
        );
        $participants = [];
        foreach (static::$db->select('SELECT user_id, state, is_unread FROM conversation_participants WHERE conversation_id = ?', [$conversation['id']]) as $row) {
            $participants[(int) $row['user_id']] = $row['state'] . ':' . (int) $row['is_unread'];
        }
        ksort($participants);
        $expected = [
            $this->mapped('user', 2) => 'active:0', $this->mapped('user', 3) => 'active:1',
            $this->mapped('user', 4) => 'active:1', $this->mapped('user', 5) => 'left:0',
        ];
        ksort($expected);
        self::assertSame($expected, $participants);
    }

    private function assertFlarum2(string $output): void
    {
        // fof/polls 2 keeps its settings together; a discussion's second poll and a poll of no discussion are left out.
        $poll = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$this->mapped('thread', 10)]) ?? [];
        self::assertSame([0, 'after_close'], [(int) $poll['change_vote'], $poll['results']]);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM polls'));
        self::assertStringContainsString('1 polls were left out: a thread here has one poll, and their discussions had another before them.', $output);
        self::assertStringContainsString('1 polls were left out: they belonged to no discussion here', $output);

        // Flarum 2's direct messages are conversations too.
        $dialog = $this->row('SELECT * FROM conversations WHERE id = ?', [$this->mapped('dialog', 1)]) ?? [];
        self::assertSame(['Hi Max, are you coming on Friday?', 2, 1], [$dialog['title'], (int) $dialog['participant_count'], (int) $dialog['reply_count']]);
        self::assertSame(
            ['Hi Max, are you coming on Friday?', 'Yes, **of course**. [attach=' . $this->conversationFile((int) $dialog['id'])['id'] . ']'],
            static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY id', [$dialog['id']]),
        );
        self::assertSame([0, 1], array_map(fn (int $member): int => (int) $this->scalar(
            'SELECT is_unread FROM conversation_participants WHERE conversation_id = ? AND user_id = ?',
            [$dialog['id'], $this->mapped('user', $member)],
        ), [2, 3]));
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM conversations'));
    }

    private function forumTitled(string $title): int
    {
        return (int) ($this->scalar('SELECT id FROM nodes WHERE title = ?', [$title]) ?? 0);
    }

    /**
     * @return list<string>
     */
    private function tagsOf(int $discussion): array
    {
        $names = array_map(strval(...), static::$db->column(
            'SELECT t.name FROM tags t INNER JOIN thread_tags tt ON tt.tag_id = t.id WHERE tt.thread_id = ?',
            [$this->mapped('thread', $discussion)],
        ));
        sort($names);
        return $names;
    }
}
