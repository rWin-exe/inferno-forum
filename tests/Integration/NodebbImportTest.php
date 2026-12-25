<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\Connection;
use Inferno\Tests\Support\NodebbFixture;
use Inferno\Tests\Support\TestDatabase;
use Inferno\Tests\Support\TestRedis;
use Inferno\User\SystemGroup;
use Override;

final class NodebbImportTest extends ImportTestCase
{
    private NodebbFixture $fixture;
    /** @var list<string> */
    private array $source = [];

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = NodebbFixture::create();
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
        // It is complete as it is.
    }

    #[Override]
    protected function source(): string
    {
        return 'nodebb';
    }

    #[Override]
    protected function fixtureDirectory(): string
    {
        return $this->fixture->directory;
    }

    #[Override]
    protected function fixtureDatabase(): string
    {
        return $this->fixture->exportPath();
    }

    #[Override]
    protected function sourceOptions(): array
    {
        return $this->source !== [] ? $this->source : ['--db=mongo-export', '--db-path=' . $this->fixture->exportPath()];
    }

    public function testImportsMembersWithTheirPasswordsGroupsAndProfiles(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Import complete.', $output);
        // The export was copied into a database to read, and the copy removed again.
        self::assertFileDoesNotExist($this->fixture->exportPath() . '.inferno.sqlite');

        // The administrator's old account is their account here.
        self::assertSame(1, $this->mapped('user', 1));
        self::assertStringContainsString('Member "Admin" is the board\'s existing account with the same e-mail address.', $output);
        $this->assertMembers($output);

        // NodeBB's passwords keep working and are replaced by the board's own hash on sign-in.
        $this->newClient()->login('Jane Doe', 'Jane-pass-1234')->assertRedirect('/');
        self::assertStringStartsWith('$argon2id$', $this->member(2)['password_hash']);
        $this->newClient()->login('Max', 'Max-pass-1234')->assertRedirect('/');
        $this->newClient()->login('Max', 'Jane-pass-1234')->assertRedirect('/login');
    }

    public function testImportsCategoriesAndWhoMaySeeThem(): void
    {
        [, $output] = $this->import();

        self::assertSame(5, (int) $this->scalar('SELECT COUNT(*) FROM nodes'));
        $community = $this->node($this->mapped('forum', 1));
        self::assertSame(['category', 'Community'], [$community['node_type'], $community['title']]);
        $news = $this->node($this->mapped('forum', 2));
        self::assertSame(['forum', 'Announcements & News', 'What is *new*', (int) $community['id']], [$news['node_type'], $news['title'], $news['description'], (int) $news['parent_id']]);
        $docs = $this->node($this->mapped('forum', 4));
        self::assertSame(['link', 'https://docs.example'], [$docs['node_type'], $docs['link_url']]);
        [$team, $old] = [$this->mapped('forum', 3), $this->mapped('forum', 5)];

        $this->page($this->client, '/forums/' . $news['id'])->assertOk()->assertSee('Q&amp;A: welcome');
        $this->page($this->client, '/forums/' . $team)->assertStatus(404);
        $this->client->get('/')->assertSee('Announcements &amp; News')->assertDontSee('Team Room')->assertDontSee('Old stuff');

        $this->createMember('Reader');
        $reader = $this->newClient();
        $reader->login('Reader', 'Member-password-1')->assertRedirect('/');
        $this->page($reader, '/forums/' . $team)->assertStatus(404);
        $this->page($reader, '/forums/' . $old)->assertStatus(404);
        $jane = $this->newClient();
        $jane->login('Jane Doe', 'Jane-pass-1234')->assertRedirect('/');
        $this->page($jane, '/forums/' . $team)->assertOk()->assertSee('Team plans');
        $this->page($jane, '/forums/' . $old)->assertStatus(404);
        $this->page($this->adminClient(), '/forums/' . $old)->assertOk();

        // The news, the team's room, a disabled category.
        self::assertSame(['r', '', ''], array_map(fn (int $forum): string => $this->writes('Reader', $forum), [2, 3, 5]));
        self::assertSame(['tr', 'tr', ''], array_map(fn (int $forum): string => $this->writes('Jane Doe', $forum), [2, 3, 5]));

        self::assertStringContainsString('Categories that were disabled in NodeBB are open only to administrators: Old stuff.', $output);
        self::assertStringContainsString("NodeBB's category moderators were not carried over", $output);
    }

    public function testImportsTopicsAndPostsWithQuotesUploadsAndTags(): void
    {
        [, $output] = $this->import();
        $this->assertTopicsAndPosts();

        // The picture and the notes came over; the file that was gone did not, nor what code showed.
        $first = $this->post(1);
        $files = static::$db->select("SELECT * FROM attachments WHERE content_type = 'post' AND content_id = ? ORDER BY id", [$first['id']]);
        self::assertSame(['cat.png', 'notes.txt'], array_column($files, 'filename'));
        self::assertSame(2, (int) $first['attach_count']);
        // One more in a chat, and one that waits with the thread to publish later.
        self::assertSame(4, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
        foreach ($files as $file) {
            self::assertFileExists($this->fixture->directory . '/target/storage/attachments/' . $file['storage_key']);
        }
        self::assertSame(
            'Hello @Max, see [attach=' . $files[0]['id'] . '] and [attach=' . $files[1]['id'] . "].\n\n"
            . "```\n@max ![not this](/assets/uploads/files/1700000000000-cat.png)\n```\n\nMissing: ![gone](/assets/uploads/files/1600000000000-gone.png) `@max` :smile:",
            $first['message'],
        );
        self::assertMatchesRegularExpression('/Attachment files missing\s+1/', $output);

        self::assertSame(1, (int) $this->thread($this->mapped('thread', 1))['is_sticky']);
        self::assertSame(['intro', 'welcome'], static::$db->column(
            'SELECT t.name FROM tags t INNER JOIN thread_tags tt ON tt.tag_id = t.id WHERE tt.thread_id = ? ORDER BY t.name',
            [$this->mapped('thread', 1)],
        ));
        self::assertSame(['planning'], static::$db->column(
            'SELECT t.name FROM tags t INNER JOIN thread_tags tt ON tt.tag_id = t.id WHERE tt.thread_id = ?',
            [$this->mapped('thread', 2)],
        ));
        self::assertSame(1, (int) $this->scalar("SELECT use_count FROM tags WHERE name = 'welcome'"));
        self::assertMatchesRegularExpression('/Tags left out\s+1/', $output);
        self::assertStringContainsString('1 topics were scheduled for later in NodeBB by somebody who is no member here; they wait for approval.', $output);
        self::assertStringContainsString('1 topic NodeBB was to publish later is a scheduled thread here', $output);

        $this->page($this->client, '/threads/' . $this->mapped('thread', 1))->assertOk()
            ->assertSee('alice@social.example')->assertSee('Jane Doe')->assertSee('Favourite colour');
    }

    public function testImportsPollsReactionsChatsAndWhatMembersFollow(): void
    {
        [, $output] = $this->import();
        $this->assertPollsReactionsChatsAndFollows();
        self::assertStringContainsString('Reactions the board has no emoji for were left out: unicorn.', $output);
        self::assertStringContainsString('1 public chat rooms were left out', $output);
    }

    public function testOldAddressesLeadToWhatWasImported(): void
    {
        self::assertSame(0, $this->import()[0]);
        $moved = fn (string $uri): string => $this->client->get($uri)->assertStatus(301)->location();
        $thread = $moved('/topic/1');
        self::assertStringStartsWith('/threads/' . $this->mapped('thread', 1), $thread);
        $member = $moved('/uid/2');
        self::assertStringStartsWith('/members/' . $this->mapped('user', 2), $member);
        $forum = $moved('/category/2');
        self::assertStringStartsWith('/forums/' . $this->mapped('forum', 2), $forum);
        $team = '/groups/' . $this->scalar("SELECT id FROM user_groups WHERE title = 'Team & Friends'") . '/team-friends';

        foreach ([
            '/topic/1/q-a-welcome' => $thread, '/topic/1/q-a-welcome/3' => $thread, '/forum/topic/1/q-a-welcome' => $thread,
            '/post/2' => '/posts/' . $this->mapped('post', 2), '/forum/post/2' => '/posts/' . $this->mapped('post', 2),
            '/category/2/announcements-news' => $forum, '/forum/category/2' => $forum,
            '/groups/team-friends' => $team, '/groups/Team-Friends/members' => $team, '/forum/groups/team-friends' => $team,
            '/uid/2/posts' => $member, '/user/jane-doe' => $member, '/user/Jane-Doe/topics' => $member, '/forum/user/jane-doe' => $member,
        ] as $old => $new) {
            self::assertSame($new, $moved($old), $old);
        }

        // What was not imported, or what a guest may not see, is not found.
        foreach (['/topic/5', '/topic/999', '/post/8', '/post/999', '/category/3/team-room', '/category/5', '/uid/6', '/user/nobody', '/user/admin%2F..', '/groups/secret-circle', '/groups/nobody'] as $uri) {
            $this->client->get($uri)->assertStatus(404);
        }
    }

    public function testRunningTheImportAgainContinuesWithoutDuplicates(): void
    {
        self::assertSame(0, $this->import()[0]);
        $tables = ['users', 'user_groups', 'user_group_members', 'group_leaders', 'group_requests', 'auth_providers', 'user_identities', 'nodes', 'threads', 'posts', 'attachments', 'polls', 'poll_votes', 'conversations',
            'conversation_messages', 'bans', 'thread_watches', 'node_watches', 'node_ignores', 'post_reactions', 'deletion_log', 'tags', 'thread_tags', 'tag_watches', 'scheduled_threads', 'thread_schedules', 'bookmarks',
            'user_ignores', 'import_names'];
        $before = array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables);

        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(array_combine($tables, $before), array_combine($tables, array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables)));
    }

    public function testRefusesWhatIsNotANodebbForum(): void
    {
        [$code, $output] = $this->import(['--db=sqlite']);
        self::assertSame(1, $code);
        self::assertStringContainsString('NodeBB 3 and 4 cannot be read from "sqlite"; use mongo-export, redis, pgsql.', $output);

        file_put_contents($this->fixture->exportPath(), '[{"_key": "global", "nextUid": 1}]');
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('The export is one JSON array (mongoexport --jsonArray)', $output);

        file_put_contents($this->fixture->exportPath(), '{"_id": {"$oid": "1"}, "_key": "user:1", "username": "x"}' . "\n");
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('holds no NodeBB forum: its "global" object is missing', $output);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM import_map'));
        self::assertFileDoesNotExist($this->fixture->exportPath() . '.inferno.sqlite');
    }

    public function testImportsFromRedis(): void
    {
        if (!TestRedis::available()) {
            self::markTestSkipped('Set INFERNO_TEST_REDIS (host:port) to test the import from Redis.');
        }
        $redis = TestRedis::client();
        $redis->command('SELECT', (string) NodebbFixture::REDIS_DATABASE);
        if ($redis->command('DBSIZE') !== 0) {
            self::markTestSkipped('Redis database ' . NodebbFixture::REDIS_DATABASE . ' is not empty; the test fills it and empties it again.');
        }
        $keys = [];
        try {
            $keys = $this->fixture->writeRedis($redis);
            [$host, $port] = explode(':', (string) getenv('INFERNO_TEST_REDIS') . ':6379');
            $password = (string) (getenv('INFERNO_TEST_REDIS_PASSWORD') ?: '');
            $this->source = ['--db=redis', "--db-host={$host}", "--db-port={$port}", '--db-name=' . NodebbFixture::REDIS_DATABASE, ...($password !== '' ? ["--db-pass={$password}"] : [])];

            [$code, $output] = $this->import();
            self::assertSame(0, $code, $output);
            $this->assertMembers($output);
            $this->assertTopicsAndPosts();
            $this->assertPollsReactionsChatsAndFollows();
        } finally {
            foreach (array_chunk($keys, 200) as $chunk) {
                $redis->command('DEL', ...$chunk);
            }
            $redis->disconnect();
        }
    }

    public function testImportsFromPostgresql(): void
    {
        if (TestDatabase::engine() !== 'pgsql') {
            self::markTestSkipped('The import from PostgreSQL runs with INFERNO_TEST_DB=pgsql.');
        }
        // NodeBB's tables, written outside the test's transaction for the import to see them.
        $credentials = TestDatabase::credentials();
        $nodebb = Connection::fromConfig(['driver' => 'pgsql', ...$credentials]);
        try {
            $this->fixture->writePostgres($nodebb);
            $this->source = ['--db=pgsql', "--db-host={$credentials['host']}", "--db-port={$credentials['port']}", "--db-name={$credentials['database']}",
                "--db-user={$credentials['username']}", "--db-pass={$credentials['password']}"];

            [$code, $output] = $this->import();
            self::assertSame(0, $code, $output);
            $this->assertMembers($output);
            $this->assertTopicsAndPosts();
            $this->assertPollsReactionsChatsAndFollows();
        } finally {
            NodebbFixture::dropPostgres($nodebb);
        }
    }

    private function assertMembers(string $output): void
    {
        self::assertSame(['Tent & tarp: choice, everyone [Dome|Tunnel & Co]', 'Shop: url, members', 'Seen at: text, everyone', 'Remarks: text, staff'], $this->profileFields());
        self::assertSame(['Tent & tarp' => 'Tunnel & Co', 'Shop' => 'https://shop.example/jane', 'Seen at' => 'Lake, Forest', 'Remarks' => 'Pays late'], $this->answers(2));
        self::assertSame([[], [3], [2]], [$this->answers(3), $this->others('member_follows', 2), $this->others('member_follows', 3)]);
        self::assertSame(["Admin: Knows Jane\nand <her> friends", 'Former member: Called on Monday'], $this->notesOf(3));
        self::assertSame([[4_000_000_000, 'Too loud'], null], [$this->holdOf(4), $this->holdOf(7)]);
        self::assertSame($this->mapped('user', 2), (int) $this->scalar('SELECT inviter_user_id FROM invited_members WHERE user_id = ?', [$this->mapped('user', 3)]));
        $reports = $this->openReports();
        self::assertSame(['post Max', 'user Max'], array_map(static fn (string $about): string => explode(':', $about)[0], array_keys($reports)));
        self::assertSame([['Jane Doe: Spam; and more', 'Former member: Offensive'], ['Jane Doe: His name']], array_values($reports));

        $jane = $this->member(2);
        self::assertSame(['Jane Doe', 'jane@old.example', 'de', 'valid'], [$jane['username'], $jane['email'], $jane['locale'], $jane['state']]);
        self::assertSame(['https://jane.example', 'Berlin', "Hi, I'm Jane.", 'Cheers, *Jane* @max'], [$jane['website'], $jane['location'], $jane['about'], $jane['signature']]);
        self::assertSame([0, 1, NodebbFixture::NOW - 799_998], [(int) $jane['show_online'], (int) $jane['avatar_version'], (int) $jane['created_at']]);
        self::assertFileExists($this->fixture->directory . '/target/public/data/avatars/0/' . $jane['id'] . '-lg.webp');
        $team = (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Team & Friends'");
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$jane['id'], $team]));
        // NodeBB's own groups are the board's; the groups it keeps for category privileges are none.
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM user_groups WHERE title IN ('registered-users', 'verified-users', 'banned-users', 'cid:2:privileges:groups:read')"));
        self::assertSame(8, (int) $this->scalar('SELECT COUNT(*) FROM user_groups'));
        // On request (what NodeBB does unless told otherwise), by invitation, open to everyone, hidden.
        $old = fn (string $title): int => (int) $this->scalar(
            "SELECT m.old_id FROM import_map m INNER JOIN user_groups g ON g.id = m.new_id WHERE m.source = 'nodebb' AND m.content_type = 'group' AND g.title = ?",
            [$title],
        );
        self::assertSame(
            [['request', [2], [7], []], ['invite', [], [], [4]], ['open', [], [], []], ['private', [], [], []]],
            array_map(fn (string $title): array => $this->groupRoles($old($title)), ['Team & Friends', 'Jury', 'Photo club', 'Secret circle']),
        );
        self::assertStringContainsString('1 request to join a group had no answer yet', $output);
        // The member it mentions, by the name they have here.
        self::assertSame('For *friends* of @Max', $this->scalar('SELECT description FROM user_groups WHERE id = ?', [$team]));

        $max = $this->member(3);
        self::assertSame([SystemGroup::Moderator->value, 'en', 0], [(int) $max['primary_group_id'], $max['locale'], (int) $max['allow_conversations']]);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$max['id'], $team]));

        // An address waiting for confirmation in NodeBB waits here too.
        self::assertSame(['paul@old.example', 'email_pending'], [$this->member(4)['email'], $this->member(4)['state']]);
        self::assertStringContainsString('1 members had not confirmed their e-mail address in NodeBB', $output);

        // A banned member is banned, with NodeBB's reason, and keeps the groups NodeBB set aside for after the ban.
        $spammer = $this->member(5);
        self::assertSame(1, (int) $spammer['is_banned']);
        $ban = $this->row('SELECT reason, created_at, expires_at FROM bans WHERE user_id = ?', [$spammer['id']]) ?? [];
        self::assertSame(['Spam & links', NodebbFixture::NOW - 5000, 0], [$ban['reason'], (int) $ban['created_at'], (int) $ban['expires_at']]);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$spammer['id'], $team]));

        // Accounts at GitHub, Discord and Google go on working once an administrator has set these services up.
        self::assertSame([
            [2, 'Discord', '80351110224678912', NodebbFixture::NOW - 799_998, 0],
            [2, 'GitHub', '5839201', NodebbFixture::NOW - 799_998, 0],
            [7, 'Google', '110248495921238986420', NodebbFixture::NOW - 799_993, 0],
        ], $this->signInAccounts());
        self::assertSame([['Discord', 'discord', 'https://discord.com'], ['GitHub', 'github', 'https://github.com'], ['Google', 'oidc', 'https://accounts.google.com']], $this->providersToSetUp());
        self::assertStringContainsString('Members keep the accounts they signed in with: GitHub (1), Discord (1), Google (1).', $output);
        // Whoever used the administrator's address in the old forum must not get into the administrator's account with theirs.
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM user_identities WHERE user_id = 1 OR subject = '666'"));
        self::assertMatchesRegularExpression('/Accounts at other services that could not be connected\s+1/', $output);

        self::assertSame(0, $this->mapped('user', 6));
        self::assertSame('', $this->member(7)['password_hash']);
        self::assertMatchesRegularExpression('/Members who must set a new password\s+1/', $output);
        self::assertSame(1, (int) $this->scalar("SELECT new_id FROM import_names WHERE source = 'nodebb' AND content_type = 'user' AND old_name = 'admin'"));
    }

    private function assertTopicsAndPosts(): void
    {
        $thread = $this->thread($this->mapped('thread', 1));
        self::assertSame(['Q&A: welcome', 42, 3], [$thread['title'], (int) $thread['view_count'], (int) $thread['reply_count']]);
        self::assertSame(1, (int) $this->thread($this->mapped('thread', 2))['is_locked']);
        $guest = $this->thread($this->mapped('thread', 3));
        self::assertSame([0, 'Visitor'], [(int) $guest['user_id'], $guest['username']]);
        $removed = $this->thread($this->mapped('thread', 4));
        self::assertSame(['deleted', 1, NodebbFixture::NOW - 50_000], [
            $removed['state'],
            (int) $this->scalar("SELECT user_id FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$removed['id']]),
            (int) $this->scalar("SELECT deleted_at FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$removed['id']]),
        ]);
        // A topic of another site is not part of the forum; one NodeBB was to publish later waits for approval when
        // nobody here can publish it, and is a scheduled thread otherwise, with its files and tags.
        self::assertSame([0, 0, 0], [$this->mapped('thread', 5), $this->mapped('post', 8), $this->mapped('thread', 6)]);
        self::assertSame('moderated', $this->thread($this->mapped('thread', 7))['state']);
        $scheduled = $this->row('SELECT * FROM scheduled_threads') ?? [];
        self::assertSame(['Coming & soon', $this->mapped('user', 2), 4_000_000_000, '["intro"]'], [$scheduled['title'], (int) $scheduled['user_id'], (int) $scheduled['publish_at'], $scheduled['tags']]);
        $file = $this->row('SELECT id, temp_key, content_id FROM attachments WHERE temp_key <> ?', ['']) ?? [];
        self::assertSame([$scheduled['attachment_key'], 0], [$file['temp_key'], (int) $file['content_id']]);
        self::assertStringContainsString((string) $file['id'], (string) $scheduled['message']);
        self::assertSame(1, preg_match('/^[a-z0-9-]{1,64}$/', (string) $scheduled['attachment_key']));

        // Its question is solved; what was pinned for a time is unpinned when it is over.
        self::assertSame(['question', $this->mapped('post', 2)], [$thread['thread_type'], (int) $thread['solution_post_id']]);
        self::assertSame(['unstick', 4_000_000_000], array_values(array_map(static fn (int|string|null $value): int|string|null => is_numeric($value) ? (int) $value : $value, $this->row('SELECT action, run_at FROM thread_schedules WHERE thread_id = ?', [$thread['id']]) ?? [])));

        // Quotes, in either way NodeBB wrote them and in whatever language, name the post they quote.
        $first = $this->post(1);
        self::assertSame('[quote="Jane Doe" post=' . $first['id'] . "]\nHello there\n[/quote]\n\nThanks!", $this->post(2)['message']);
        self::assertSame('[quote="Max" post=' . $this->post(2)['id'] . "]\nThanks!\n[/quote]\n\nGern.", $this->post(3)['message']);
        self::assertStringContainsString('<blockquote', $this->post(2)['message_html']);

        $edited = $this->post(4);
        self::assertSame('Team only :camp_fire: `:fire-place:`', $edited['message']);
        self::assertSame([1, 1, NodebbFixture::NOW - 79_000], [(int) $edited['edit_count'], (int) $edited['last_edit_user_id'], (int) $edited['last_edit_at']]);
        $visitor = $this->post(5);
        self::assertSame([0, 'Visitor', '203.0.113.5'], [(int) $visitor['user_id'], $visitor['username'], $visitor['ip']]);
        $oops = $this->post(7);
        self::assertSame(['deleted', 1], [$oops['state'], (int) $this->scalar("SELECT user_id FROM deletion_log WHERE content_type = 'post' AND content_id = ?", [$oops['id']])]);
        $remote = $this->post(9);
        self::assertSame([0, 'alice@social.example', 'Federated reply'], [(int) $remote['user_id'], $remote['username'], $remote['message']]);
    }

    private function assertPollsReactionsChatsAndFollows(): void
    {
        self::assertSame(['brand-new', 'welcome'], static::$db->column('SELECT t.name FROM tag_watches w INNER JOIN tags t ON t.id = w.tag_id WHERE w.user_id = ? ORDER BY t.name', [$this->mapped('user', 3)]));
        [$welcome, $plans] = [$this->mapped('thread', 1), $this->mapped('thread', 2)];
        $options = fn (int $thread): array => array_map(
            static fn (array $row): array => [$row['label'], (int) $row['vote_count']],
            static::$db->select('SELECT label, vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$thread]),
        );
        // As nodebb-plugin-poll 4 keeps polls…
        $lunch = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$plans]) ?? [];
        self::assertSame(['Lunch?', 3, 1, 1, 0], [$lunch['question'], (int) $lunch['voter_count'], (int) $lunch['max_choices'], (int) $lunch['change_vote'], (int) $lunch['close_at']]);
        self::assertSame([['Pizza', 2], ['Salad', 1]], $options($plans));
        // …and as earlier versions did.
        $colour = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$welcome]) ?? [];
        self::assertSame(['Favourite colour', 2, 2, 0, NodebbFixture::NOW + 3600], [$colour['question'], (int) $colour['voter_count'], (int) $colour['max_choices'], (int) $colour['change_vote'], (int) $colour['close_at']]);
        self::assertSame([['Red', 1], ['Blue', 2]], $options($welcome));

        // Upvotes are likes (not of one's own post); reactions with an emoji the board has come over, one per member and post.
        // (By title: MariaDB tells emoji apart from text, not from each other.)
        $haha = (int) $this->scalar("SELECT id FROM reactions WHERE title = 'Haha'");
        $like = (int) $this->scalar('SELECT id FROM reactions ORDER BY display_order, id LIMIT 1');
        $reactions = array_map(
            static fn (array $row): string => "{$row['post_id']}:{$row['user_id']}:{$row['reaction_id']}",
            static::$db->select('SELECT post_id, user_id, reaction_id FROM post_reactions ORDER BY post_id, user_id'),
        );
        [$first, $second] = [(int) $this->post(1)['id'], (int) $this->post(2)['id']];
        $expected = ["{$first}:{$this->mapped('user', 3)}:{$like}", "{$second}:1:{$haha}", "{$second}:{$this->mapped('user', 2)}:{$like}"];
        sort($expected);
        sort($reactions);
        self::assertSame($expected, $reactions);
        $counts = static function (array $post): array {
            $counts = json_decode((string) $post['reaction_counts'], true);
            self::assertIsArray($counts);
            ksort($counts);
            return $counts;
        };
        self::assertSame([$like => 1], $counts($this->post(1)));
        $both = [$like => 1, $haha => 1];
        ksort($both);
        self::assertSame($both, $counts($this->post(2)));

        // Chat rooms are conversations among their members, without what NodeBB wrote itself.
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM conversations'));
        $lunchChat = $this->row('SELECT * FROM conversations WHERE id = ?', [$this->mapped('conversation', 1)]) ?? [];
        self::assertSame(['Hi @Max! Lunch tomorrow?', 1, 2], [$lunchChat['title'], (int) $lunchChat['reply_count'], (int) $lunchChat['participant_count']]);
        $menu = $this->conversationFile((int) $lunchChat['id']);
        self::assertSame(['notes.txt', $this->mapped('user', 3)], [$menu['filename'], (int) $menu['user_id']]);
        self::assertSame(
            ['Hi @Max! Lunch tomorrow?', 'Sure, see [attach=' . $menu['id'] . ']'],
            static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY id', [$lunchChat['id']]),
        );
        self::assertSame([0, 1], array_map(fn (int $member): int => (int) $this->scalar(
            'SELECT is_unread FROM conversation_participants WHERE conversation_id = ? AND user_id = ?',
            [$lunchChat['id'], $this->mapped('user', $member)],
        ), [2, 3]));
        $old = $this->row('SELECT * FROM conversations WHERE id = ?', [$this->mapped('conversation', 3)]) ?? [];
        self::assertSame('Old & dusty', $old['title']);
        self::assertSame(['Old hello', 'Old reply'], static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY created_at, id', [$old['id']]));
        self::assertSame(0, $this->mapped('conversation', 2));

        // Followed topics notify by e-mail where the member chose e-mails for replies; a watched category is watched.
        $watches = static::$db->select('SELECT thread_id, notify_email FROM thread_watches WHERE user_id = ? ORDER BY thread_id', [$this->mapped('user', 2)]);
        self::assertSame([[$welcome, 1], [$plans, 1]], array_map(static fn (array $row): array => [(int) $row['thread_id'], (int) $row['notify_email']], $watches));
        self::assertSame(0, (int) $this->scalar('SELECT notify_email FROM thread_watches WHERE user_id = ? AND thread_id = ?', [$this->mapped('user', 3), $welcome]));
        self::assertSame([$this->mapped('forum', 2)], array_map(intval(...), static::$db->column('SELECT node_id FROM node_watches WHERE user_id = ?', [$this->mapped('user', 2)])));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM node_watches WHERE user_id = ?', [$this->mapped('user', 3)]));
        // A category ignored there is an ignored forum here.
        self::assertSame(
            [$this->mapped('user', 3) . ':' . $this->mapped('forum', 2)],
            array_map(static fn (array $row): string => "{$row['user_id']}:{$row['node_id']}", static::$db->select('SELECT user_id, node_id FROM node_ignores')),
        );

        self::assertSame([(int) $this->post(1)['id']], array_map(intval(...), static::$db->column('SELECT post_id FROM bookmarks WHERE user_id = ?', [$this->mapped('user', 3)])));
        self::assertSame([$this->mapped('user', 5)], array_map(intval(...), static::$db->column('SELECT ignored_user_id FROM user_ignores WHERE user_id = ?', [$this->mapped('user', 2)])));
    }
}
