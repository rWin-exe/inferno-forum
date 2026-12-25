<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\Connection;
use Inferno\Settings\Setting;
use Inferno\Tests\Support\DiscourseFixture;
use Inferno\Tests\Support\TestClient;
use Inferno\Tests\Support\TestDatabase;
use Inferno\User\SystemGroup;
use Override;

final class DiscourseImportTest extends ImportTestCase
{
    private DiscourseFixture $fixture;
    /** @var list<string> */
    private array $source = [];

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = DiscourseFixture::create();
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
        $this->fixture->remove();
        $this->fixture = DiscourseFixture::create(voting: true);
        $this->fixture->addEmoji();
        $this->fixture->connection()->execute('UPDATE polls SET type = 1, max = 2 WHERE id = (SELECT MIN(id) FROM polls)');
    }

    #[Override]
    protected function source(): string
    {
        return 'discourse';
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
        self::assertSame(1, $this->mapped('user', 1));
        self::assertStringContainsString('Member "admin" is the board\'s existing account with the same e-mail address.', $output);
        $this->assertMembers($output);
        self::assertMatchesRegularExpression('/Members who must set a new password\s+6/', $output);

        // Discourse's passwords (600,000 iterations of PBKDF2 now, 64,000 before) keep working and are replaced on sign-in;
        // one that had expired does not.
        $this->newClient()->login('jane_doe', 'Jane-pass-1234')->assertRedirect('/');
        self::assertStringStartsWith('$argon2id$', $this->member(2)['password_hash']);
        $this->newClient()->login('Max', 'Max-pass-1234')->assertRedirect('/');
        $this->newClient()->login('Max', 'Jane-pass-1234')->assertRedirect('/login');
        self::assertSame('', $this->member(6)['password_hash']);
    }

    public function testEmojiOfTheCommunitysOwnComeOver(): void
    {
        $this->fixture->addEmoji();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);

        self::assertSame(
            [['shortcode' => 'camp_fire', 'category' => ''], ['shortcode' => 'emoji_2024', 'category' => 'the years']],
            static::$db->select('SELECT shortcode, category FROM custom_emoji ORDER BY shortcode'),
        );
        self::assertSame('Use it :camp_fire: :emoji_2024: :tada: :far_away: :camp_fire: `:2024:`', $this->post(102)['message']);
        self::assertStringContainsString('Smilies whose picture is missing', $output);
    }

    public function testImportsCategoriesAsForumsWithWhoMaySeeThemAndPostThere(): void
    {
        self::assertSame(0, $this->import()[0]);
        $this->assertForums();
        [$general, $announcements, $help, $staff, $beta] = array_map(fn (int $old): int => $this->mapped('forum', $old), [2, 3, 4, 5, 6]);
        // A category's topic template starts new threads here too.
        self::assertSame(["**What happened:**\n\n**What I expected:**", ''], [
            (string) $this->scalar('SELECT thread_template FROM nodes WHERE id = ?', [$help]),
            (string) $this->scalar('SELECT thread_template FROM nodes WHERE id = ?', [$general]),
        ]);

        // Guests see what was not restricted.
        foreach ([$general, $announcements, $help] as $forum) {
            $this->page($this->client, '/forums/' . $forum)->assertOk();
        }
        foreach ([$staff, $beta] as $forum) {
            $this->page($this->client, '/forums/' . $forum)->assertStatus(404);
        }

        // A member here has what "everyone" had: topics in General, reading in Announcements and Help.
        $this->createMember('Reader');
        $reader = $this->signedIn('Reader', 'Member-password-1');
        $reader->get("/forums/{$general}/post-thread")->assertOk();
        $reader->get("/forums/{$announcements}/post-thread")->assertStatus(403);
        $reader->get("/forums/{$help}/post-thread")->assertStatus(403);
        $reader->get("/forums/{$beta}/post-thread")->assertStatus(404);

        // Trust level 1 started topics in Help; the beta testers saw Beta and replied there, but started no topics.
        $jane = $this->signedIn('jane_doe', 'Jane-pass-1234');
        $jane->get("/forums/{$help}/post-thread")->assertOk();
        $jane->get("/forums/{$beta}/post-thread")->assertStatus(403);
        $feedback = $this->mapped('thread', 14);
        $jane->post("/threads/{$feedback}/reply", ['message' => 'Still broken for me.'])->assertRedirect();
        self::assertSame('Still broken for me.', $this->scalar('SELECT message FROM posts WHERE thread_id = ? ORDER BY id DESC', [$feedback]));
        $max = $this->signedIn('Max', 'Max-pass-1234');
        $max->get("/forums/{$help}/post-thread")->assertOk();
        $max->get("/forums/{$beta}")->assertStatus(404);

        // The staff looked at new topics in General and at replies in Help before anybody else did.
        self::assertSame(['t?r', '', ''], array_map(fn (int $old): string => $this->writes('Reader', $old), [2, 3, 4]));
        self::assertSame(['t?r', '', 'tr?'], array_map(fn (int $old): string => $this->writes('jane_doe', $old), [2, 3, 4]));
        self::assertSame(['tr', 'tr', 'tr'], array_map(fn (int $old): string => $this->writes('moderator', $old), [2, 3, 4]));

        // Staff wrote in Announcements and saw Staff and Beta.
        $moderator = $this->signedIn('moderator', 'Mod-pass-1234');
        $moderator->get("/forums/{$announcements}/post-thread")->assertOk();
        $this->page($moderator, '/forums/' . $staff)->assertOk()->assertSee('Staff only plans');
        $moderator->get("/forums/{$beta}/post-thread")->assertOk();
    }

    public function testImportsTopicsAndPostsWithFilesQuotesAndFormatting(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertTopicsAndPosts($output);
    }

    public function testImportsPollsReactionsConversationsSuspensionsAndFollows(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertPollsAndReactions($output);
        $this->assertConversations($output);
        $this->assertFollowsAndBookmarks();
        self::assertStringContainsString('1 member could not write in the old forum, or only with approval', $output);
        self::assertSame('Too loud', ($this->holdOf(9) ?? [0, ''])[1]);
        self::assertSame(['last_post', 'created'], [$this->countsAndSorts(2)[1], $this->countsAndSorts(3)[1]]);
    }

    /** Passwords in the members' table with their algorithm; the accepted answer in discourse-solved's table of solved topics. */
    public function testImportsDiscourse2025(): void
    {
        $this->assertOlderVersion('2025');
        self::assertSame(5, (int) $this->scalar('SELECT COUNT(*) FROM post_reactions'));
        self::assertSame(['php', 'release'], $this->tagsOf(11));
    }

    /**
     * Passwords in the members' table with 64,000 iterations and no algorithm; the accepted answer in a custom field
     * of the topic; bookmarks of posts only; no tag synonyms; no discourse-reactions (likes only).
     */
    public function testImportsDiscourse2022(): void
    {
        $this->assertOlderVersion('2022');
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM post_reactions'));
        self::assertSame(['php-lang', 'release'], $this->tagsOf(11));
    }

    /** The plugin discourse-topic-voting, with the names its tables had before 2024 too. */
    public function testImportsCategoriesWithVotesAsSuggestionForums(): void
    {
        foreach (['2022', '2026'] as $i => $version) {
            if ($i > 0) {
                parent::tearDown();
                parent::setUp();
            }
            $this->fixture->remove();
            $this->fixture = DiscourseFixture::create($version, voting: true);
            [$code, $output] = $this->import();
            self::assertSame(0, $code, $output);
            $this->assertSuggestions($output);
        }

        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM thread_votes'));
    }

    public function testOldAddressesLeadToWhatWasImported(): void
    {
        self::assertSame(0, $this->import()[0]);
        $moved = fn (string $uri, ?TestClient $client = null): string => ($client ?? $this->client)->get($uri)->assertStatus(301)->location();
        $thread = $moved('/t/how-do-i-install-php-8-6/10');
        self::assertStringStartsWith('/threads/' . $this->mapped('thread', 10), $thread);
        $answer = '/posts/' . $this->post(102)['id'];
        $member = $moved('/u/jane_doe');
        self::assertStringStartsWith('/members/' . $this->mapped('user', 2), $member);
        $general = $moved('/c/general/2');
        self::assertStringStartsWith('/forums/' . $this->mapped('forum', 2), $general);
        $help = $moved('/c/help/4');
        $php = '/tags/' . $this->scalar("SELECT id FROM tags WHERE name = 'php'") . '/php';
        $testers = '/groups/' . $this->mapped('group', 41) . '/beta-testers';

        foreach ([
            '/t/how-do-i-install-php-8-6/10/1' => $thread, '/t/10' => $thread, '/t/10/1' => $thread, '/t/how-do-i-install-php-8-6/10/last' => $thread,
            '/forum/t/how-do-i-install-php-8-6/10' => $thread, '/t/how-do-i-install-php-8-6/10.rss' => $thread, '/t/anything/10?u=jane_doe' => $thread,
            // A post that did not come over (a small action like "closed the topic"): its topic.
            '/t/how-do-i-install-php-8-6/10/4' => $thread, '/t/10/4' => $thread,
            '/t/how-do-i-install-php-8-6/10/2' => $answer, '/t/10/2' => $answer, '/p/102' => $answer, '/p/102/2' => $answer, '/forum/p/102' => $answer,
            '/u/JANE_DOE' => $member, '/u/jane_doe/activity' => $member, '/users/jane_doe' => $member, '/forum/users/Jane_Doe/summary' => $member,
            '/c/general' => $general, '/c/2' => $general, '/c/general/2/l/latest' => $general, '/c/general/none' => $general, '/c/general/l/top.rss' => $general,
            '/c/help' => $help, '/forum/c/help/4' => $help,
            '/tag/php' => $php, '/tag/PHP/l/latest' => $php, '/tag/php/1' => $php, '/forum/tag/php' => $php,
            '/g/beta-testers' => $testers, '/g/Beta-Testers/members' => $testers, '/groups/beta-testers' => $testers, '/forum/g/beta-testers' => $testers,
            // Discourse's permalinks: addresses of the forum before it.
            '/viewtopic.php?t=123' => $thread, '/viewtopic.php?p=456' => $answer, '/forum/viewforum.php?f=7' => $help,
            '/memberlist.php?mode=viewprofile&u=9' => $member, '/archive/t-55.html' => '/threads/' . $this->mapped('thread', 12) . '/welcome-to-general',
            '/tags.php?tag=php' => $php,
        ] as $old => $new) {
            self::assertSame($new, $moved($old), $old);
        }

        // A category and a topic in it below another: /c/<parent>/<slug>/<id>, before 2.4 without the id.
        $beta = '/forums/' . $this->mapped('forum', 6);
        $moderator = $this->signedIn('moderator', 'Mod-pass-1234');
        self::assertStringStartsWith($beta, $moved('/c/general/beta/6', $moderator));
        self::assertStringStartsWith($beta, $moved('/c/general/beta', $moderator));
        self::assertStringStartsWith('/threads/' . $this->mapped('thread', 13), $moved('/viewtopic.php?t=124', $moderator));

        // What was not imported, or what a guest may not see, is not found.
        foreach ([
            '/t/staff-only-plans/13', '/t/13', '/c/general/beta/6', '/c/staff/5', '/c/staff', '/t/deleted-topic/16', '/t/hi-max/20', '/t/999',
            '/t/anything/abc', '/p/104', '/p/999', '/u/system', '/u/nobody', '/tag/secret', '/tag/nothing', '/c/nothing',
            '/viewtopic.php?t=124', '/links.php?id=3', '/old/forum/12', '/viewtopic.php?t=999', '/g/insiders', '/g/trust_level_1', '/g/nothing',
        ] as $uri) {
            $this->client->get($uri)->assertStatus(404);
        }
    }

    public function testWebsitesKeepTheirComments(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);

        self::assertSame([
            ['title' => 'blog.example', 'origins' => "https://blog.example\nhttp://blog.example", 'node_id' => $this->mapped('forum', 4), 'user_id' => $this->mapped('user', 2)],
            ['title' => 'news.example:8443', 'origins' => 'https://news.example:8443', 'node_id' => 0, 'user_id' => $this->mapped('user', 3)],
        ], static::$db->select('SELECT title, origins, node_id, user_id FROM websites ORDER BY title'));
        self::assertMatchesRegularExpression('/Pages of websites with comments\s+2/', $output);
        self::assertStringContainsString("this board's code in place of Discourse's", $output);
        self::assertStringContainsString('1 of those websites could show comments only on some of their pages', $output);

        // Discourse kept the addresses in small letters, without the slash and sometimes from before the website moved to https.
        $thread = '/threads/' . $this->mapped('thread', 10) . '/how-do-i-install-php-8-6';
        foreach (['https://blog.example/2024/Install-PHP/', 'https://blog.example/2024/install-php?utm_source=mail', 'http://blog.example/2024/install-php'] as $page) {
            self::assertSame($thread, explode('#', $this->client->get('/comments?url=' . rawurlencode($page))->location())[0], $page);
            self::assertNull($this->client->get('/embed/comments?url=' . rawurlencode($page))->assertOk()->header('X-Frame-Options'));
        }
        self::assertStringStartsWith('/threads/' . $this->mapped('thread', 12) . '/', $this->client->get('/comments?url=https://blog.example/welcome')->location());
        $this->client->get('/embed/comments?url=https://blog.example/gone')->assertOk()->assertSee('No comments yet.');
        $this->client->get('/embed/comments?url=https://elsewhere.example/install-php')->assertStatus(404);
    }

    public function testRunningTheImportAgainContinuesWithoutDuplicates(): void
    {
        self::assertSame(0, $this->import()[0]);
        $tables = ['users', 'user_groups', 'user_group_members', 'group_leaders', 'group_requests', 'invited_members', 'auth_providers', 'user_identities', 'nodes', 'threads', 'posts', 'attachments', 'polls', 'poll_votes', 'conversations',
            'conversation_messages', 'conversation_participants', 'bans', 'thread_watches', 'node_watches', 'node_ignores', 'tag_watches', 'post_reactions',
            'deletion_log', 'tags', 'thread_tags', 'bookmarks', 'user_ignores', 'import_names', 'websites', 'website_pages'];
        $before = array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables);

        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(array_combine($tables, $before), array_combine($tables, array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables)));
    }

    public function testWithoutDiscoursesDirectoryUploadsStayLinks(): void
    {
        [$code, $output] = $this->import(['--path=']);
        self::assertSame(0, $code, $output);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
        self::assertSame(0, (int) $this->member(2)['avatar_version']);
        self::assertStringContainsString("Avatars were not imported: give Discourse's directory (--path) to bring them over.", $output);
        self::assertStringContainsString("Uploads were not imported: give Discourse's directory (--path) to bring them over.", $output);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM conversation_messages WHERE message = ?', ['Yes! Here is the map: ![map](' . $this->fixture->url('photo') . ')']));
        self::assertStringContainsString(
            "Here is my setup:\n\n![diagram](" . $this->fixture->url('diagram') . ')',
            $this->post(101)['message'],
        );
        self::assertStringEndsWith(
            'See [manual.pdf](' . $this->fixture->url('manual', 'pdf') . ') (54 Bytes) @jane_doe :slight_smile:',
            $this->post(102)['message'],
        );
    }

    public function testRefusesWhatIsNotADiscourseForum(): void
    {
        $discourse = $this->fixture->connection();
        $discourse->execute('ALTER TABLE posts RENAME COLUMN raw TO body');
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString("This database does not look like Discourse's: its posts have no \"raw\" text.", $output);

        $discourse->execute('DROP TABLE category_groups');
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('category_groups', $output);

        [$code, $output] = $this->import(['--prefix=forum_']);
        self::assertSame(1, $code);
        self::assertStringContainsString('These tables are missing (is the table prefix "forum_" right?): forum_users, forum_user_emails,', $output);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM import_map'));

        // Discourse runs on PostgreSQL.
        $this->source = ['--db=mysql', '--db-host=127.0.0.1', '--db-name=discourse', '--db-user=discourse'];
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('Discourse cannot be read from "mysql"; use pgsql, sqlite.', $output);
    }

    public function testImportsFromPostgresql(): void
    {
        if (TestDatabase::engine() !== 'pgsql') {
            self::markTestSkipped('The import from PostgreSQL runs with INFERNO_TEST_DB=pgsql.');
        }
        // Discourse's tables, with a prefix beside the board's, written outside the test's transaction for the import to see them.
        $credentials = TestDatabase::credentials();
        $discourse = Connection::fromConfig(['driver' => 'pgsql', ...$credentials]);
        $this->fixture->remove();
        $this->fixture = DiscourseFixture::create(voting: true);
        try {
            $this->fixture->write($discourse, 'discourse_');
            $this->source = ['--db=pgsql', "--db-host={$credentials['host']}", "--db-port={$credentials['port']}", "--db-name={$credentials['database']}",
                "--db-user={$credentials['username']}", "--db-pass={$credentials['password']}", '--prefix=discourse_'];

            [$code, $output] = $this->import();
            self::assertSame(0, $code, $output);
            $this->assertMembers($output);
            $this->assertForums();
            $this->assertTopicsAndPosts($output);
            $this->assertSuggestions($output);
            $this->assertPollsAndReactions($output);
            $this->assertConversations($output);
            $this->assertFollowsAndBookmarks();
        } finally {
            $this->fixture->drop($discourse, 'discourse_');
        }
    }

    private function assertOlderVersion(string $version): void
    {
        $this->fixture->remove();
        $this->fixture = DiscourseFixture::create($version);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertMembers($output);
        self::assertMatchesRegularExpression('/Members who must set a new password\s+5/', $output);
        $this->newClient()->login('Max', 'Max-pass-1234')->assertRedirect('/');
        self::assertStringStartsWith('$argon2id$', $this->member(4)['password_hash']);
        $this->assertForums();
        self::assertSame((int) $this->post(102)['id'], (int) $this->thread($this->mapped('thread', 10))['solution_post_id']);
        $this->assertFollowsAndBookmarks();
    }

    private function signedIn(string $login, string $password): TestClient
    {
        $client = $this->newClient();
        $client->login($login, $password)->assertRedirect('/');
        return $client;
    }

    private function assertMembers(string $output): void
    {
        self::assertSame(['Seen at: text, everyone', 'Tent: choice, everyone, required [Dome|Tunnel]', 'Vegetarian: choice, everyone [Yes|No]', 'Remarks: text, staff'], $this->profileFields());
        self::assertSame(['Seen at' => 'Lake, Forest', 'Tent' => 'Tunnel', 'Vegetarian' => 'Yes'], $this->answers(2));
        // Max had hidden his profile, which everybody would see here; what only the team saw it still does.
        self::assertSame(['Remarks' => 'Pays late'], $this->answers(4));
        self::assertSame(['', '', ''], [(string) $this->member(4)['about'], $this->member(4)['location'], $this->member(4)['website']]);
        self::assertMatchesRegularExpression('/Profiles not everybody could see, left empty\s+1\b/', $output);
        self::assertSame([['reason' => 'Hi Max', 'by' => 'moderator', 'message' => 'Hi Max, are you coming on Friday?']], $this->warningsOf(4));
        self::assertSame(['moderator: Knows Jane'], $this->notesOf(4));
        self::assertSame(['post Max: Welcome to General' => ['jane_doe: Spam', 'Admin: Thanks for testing.', 'Discourse: Inappropriate']], $this->openReports());
        self::assertSame([['webmaster', 'boss'], ['*.spam.example', '*.junk.example']], [$this->addedLines(Setting::ReservedUsernames), $this->addedLines(Setting::BlockedEmailDomains)]);

        $jane = $this->member(2);
        self::assertSame(
            ['jane_doe', 'jane@old.example', 'de', 'valid', "Hi, I am **Jane**.\nI like PHP.", 'Hamburg', 'https://jane.example', 'Europe/Berlin', 'Helper', 'Jane from **Hamburg**'],
            [$jane['username'], $jane['email'], $jane['locale'], $jane['state'], $jane['about'], $jane['location'], $jane['website'], $jane['timezone'], $jane['custom_title'], $jane['signature']],
        );
        self::assertSame([1, 1, 1, DiscourseFixture::NOW - 800_000, DiscourseFixture::NOW - 1_000, SystemGroup::Registered->value], [
            (int) $jane['show_online'], (int) $jane['avatar_version'], (int) $jane['allow_conversations'], (int) $jane['created_at'], (int) $jane['last_activity_at'],
            (int) $jane['primary_group_id'],
        ]);
        self::assertFileExists($this->fixture->directory . '/target/public/data/avatars/0/' . $jane['id'] . '-lg.webp');
        self::assertStringContainsString('1 members had a full name in Discourse; here they go by their username.', $output);
        self::assertStringContainsString('1 members were staged in Discourse (they only wrote by e-mail); they can sign in after choosing a password.', $output);

        // Custom groups come over with their members; the trust level a category was opened to is a group of those at that level or above.
        self::assertSame(['Beta testers', 'translators', 'Trust level 1'], array_map(
            fn (int $old): string => (string) $this->scalar('SELECT title FROM user_groups WHERE id = ?', [$this->mapped('group', $old)]),
            [41, 42, 11],
        ));
        self::assertSame(['Beta testers', 'Trust level 1'], $this->groupsOf(2));
        self::assertSame(['Trust level 1', 'translators'], $this->groupsOf(4));
        // On request, open to everyone, filled by its owners, and two that not everyone saw; trust levels are for the administrators to decide.
        self::assertSame(
            [['request', [2], [4], []], ['open', [], [], []], ['invite', [], [], []], ['private', [], [], []], ['private', [], [], []], ['internal', [], [], []]],
            array_map($this->groupRoles(...), [41, 42, 43, 44, 45, 11]),
        );
        $request = $this->row('SELECT note, created_at FROM group_requests WHERE user_id = ?', [$this->mapped('user', 4)]) ?? [];
        self::assertSame(['I love new things', DiscourseFixture::NOW - 5_000], [$request['note'], (int) $request['created_at']]);
        self::assertStringContainsString('1 request to join a group had no answer yet', $output);
        self::assertStringContainsString('Discourse showed "Watch list" to its owners or the staff only; here its members see it too.', $output);
        self::assertStringNotContainsString('Discourse showed "Insiders"', $output);
        // Max came with Jane's invitation; nobody is left who invited the moderator.
        self::assertSame(
            [[$this->mapped('user', 4), $this->mapped('user', 2), DiscourseFixture::NOW - 690_000]],
            array_map(static fn (array $row): array => [(int) $row['user_id'], (int) $row['inviter_user_id'], (int) $row['created_at']], static::$db->select('SELECT * FROM invited_members')),
        );
        // Accounts at GitHub, Discord and Google go on working once an administrator has set these services up.
        self::assertSame([
            [2, 'GitHub', '5839201', DiscourseFixture::NOW - 790_000, DiscourseFixture::NOW - 1_000],
            [2, 'Google', '110248495921238986420', DiscourseFixture::NOW - 780_000, DiscourseFixture::NOW - 700_000],
            [4, 'Discord', '80351110224678912', DiscourseFixture::NOW - 690_000, DiscourseFixture::NOW - 2_000],
        ], $this->signInAccounts());
        self::assertSame([['Discord', 'discord', 'https://discord.com'], ['GitHub', 'github', 'https://github.com'], ['Google', 'oidc', 'https://accounts.google.com']], $this->providersToSetUp());
        self::assertStringContainsString('Members keep the accounts they signed in with: GitHub (1), Google (1), Discord (1). They work once you set each service up under "Sign-in providers" in the Admin control panel, with a client of the board\'s own.', $output);
        self::assertStringContainsString('Members also signed in with facebook (1); these connections could not come over.', $output);
        // Whoever used the administrator's address in the old forum must not get into the administrator's account with theirs.
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM user_identities WHERE user_id = 1 OR subject = '666'"));
        self::assertMatchesRegularExpression('/Accounts at other services that could not be connected\s+1/', $output);
        // The description mentions a member, who is one here too.
        self::assertSame('For **early** birds: ask @jane_doe.', $this->scalar('SELECT description FROM user_groups WHERE id = ?', [$this->mapped('group', 41)]));
        $max = $this->member(4);
        self::assertSame(['Max', 0, 0, 'America/New_York'], [$max['username'], (int) $max['show_online'], (int) $max['allow_conversations'], $max['timezone']]);
        self::assertSame(SystemGroup::Moderator->value, (int) $this->member(3)['primary_group_id']);
        self::assertSame(['Registered', 'Trust level 1'], $this->groupsOf(3));

        // Waiting for confirmation, waiting for approval, staged; Discourse's own accounts are no members here.
        self::assertSame(['email_pending', 'moderated', 'email_pending'], [$this->member(5)['state'], $this->member(6)['state'], $this->member(7)['state']]);
        self::assertSame([0, 0], [$this->mapped('user', -1), $this->mapped('user', -2)]);

        // Suspensions still running are bans with the reason staff gave; a thousand years is a ban without end.
        $ban = fn (int $old): array => $this->row('SELECT reason, expires_at FROM bans WHERE user_id = ?', [$this->mapped('user', $old)]) ?? [];
        self::assertSame(['Spam links', 0], [$ban(8)['reason'], (int) $ban(8)['expires_at']]);
        self::assertSame(['Cooling off', 4_070_908_800], [$ban(9)['reason'], (int) $ban(9)['expires_at']]);
        self::assertSame([], $ban(10));
        self::assertSame($this->mapped('user', 2), (int) $this->scalar("SELECT new_id FROM import_names WHERE source = 'discourse' AND content_type = 'user' AND old_name = 'jane_doe'"));
    }

    private function assertForums(): void
    {
        $forums = [];
        foreach (static::$db->select('SELECT id, node_type, title, parent_id FROM nodes ORDER BY display_order, id') as $node) {
            $parent = (int) $node['parent_id'];
            $forums[] = $node['node_type'] . ':' . $node['title'] . ($parent > 0 ? ' < ' . $this->scalar('SELECT title FROM nodes WHERE id = ?', [$parent]) : '');
        }
        // Uncategorized had no topics; a topic of a category that is gone is in an "Uncategorized" of the import's own.
        self::assertSame(['forum:Beta < General', 'forum:General', 'forum:Announcements', 'forum:Help', 'forum:Staff', 'forum:Uncategorized'], $forums);
        self::assertSame('Talk about anything & everything.', $this->node($this->mapped('forum', 2))['description']);
    }

    private function assertSuggestions(string $output): void
    {
        $general = $this->mapped('forum', 2);
        self::assertSame(['suggestions', 'votes'], [$this->node($general)['forum_mode'], $this->node($general)['default_sort']]);
        self::assertSame(['mixed', 'discussions'], array_map(fn (int $category): string => (string) $this->node($this->mapped('forum', $category))['forum_mode'], [4, 3]));
        $kinds = [];
        foreach ([10, 11, 12, 15, 16, 17, 18] as $topic) {
            $thread = $this->thread($this->mapped('thread', $topic));
            $kinds[$topic] = [$thread['thread_type'], $thread['suggestion_status'], (int) $thread['vote_count']];
        }
        // Not the author's own vote, nor one by nobody any more; closing a topic gave its votes back to those who gave them, yet they still count.
        self::assertSame([
            10 => ['question', '', 0], 11 => ['discussion', '', 0], 12 => ['suggestion', 'open', 2], 15 => ['suggestion', 'open', 0],
            16 => ['suggestion', 'open', 0], 17 => ['discussion', '', 0], 18 => ['suggestion', 'open', 1],
        ], $kinds);
        self::assertSame(
            [[$this->mapped('user', 2), DiscourseFixture::NOW - 299_998], [$this->mapped('user', 3), DiscourseFixture::NOW - 299_997]],
            array_map(static fn (array $row): array => array_map(intval(...), array_values($row)), static::$db->select('SELECT user_id, created_at FROM thread_votes WHERE thread_id = ? ORDER BY user_id', [$this->mapped('thread', 12)])),
        );
        self::assertMatchesRegularExpression('/Suggestions\s+4/', $output);
        self::assertStringContainsString('Topics with votes in Discourse have no status: all 4 suggestions are open for votes now.', $output);
    }

    private function assertTopicsAndPosts(string $output): void
    {
        self::assertSame([9, 18], [(int) $this->scalar('SELECT COUNT(*) FROM threads'), (int) $this->scalar('SELECT COUNT(*) FROM posts')]);
        // A question in a category with accepted answers, solved by the answer accepted first.
        $question = $this->thread($this->mapped('thread', 10));
        self::assertSame([$this->mapped('forum', 4), 'question', (int) $this->post(102)['id'], 120, 2], [
            (int) $question['node_id'], $question['thread_type'], (int) $question['solution_post_id'], (int) $question['view_count'], (int) $question['reply_count'],
        ]);
        self::assertStringContainsString('1 further accepted answers were left out: a question here has one solution, the answer accepted first.', $output);
        self::assertSame(['install', 'php'], $this->tagsOf(10));
        // A synonym is its tag; a tag only staff saw is left out.
        self::assertSame(['php', 'release'], $this->tagsOf(11));
        self::assertMatchesRegularExpression('/Tags only some groups could see, left out of topics\s+1/', $output);
        $release = $this->thread($this->mapped('thread', 11));
        self::assertSame([1, 1, 'discussion'], [(int) $release['is_sticky'], (int) $release['is_locked'], $release['thread_type']]);
        // Pinned globally: announced in every forum until Discourse would unpin it. A pin that has ended is gone.
        $announcement = $this->row('SELECT node_id, starts_at, ends_at FROM thread_announcements WHERE thread_id = ?', [$release['id']]) ?? [];
        self::assertSame([0, DiscourseFixture::NOW - 480_000, DiscourseFixture::NOW + 200_000_000], array_map(intval(...), array_values($announcement)));
        $welcome = $this->thread($this->mapped('thread', 12));
        self::assertSame(0, (int) $welcome['is_sticky']);
        self::assertNull($this->row('SELECT 1 FROM thread_announcements WHERE thread_id = ?', [$welcome['id']]));

        self::assertSame('moderated', $this->thread($this->mapped('thread', 15))['state']);
        self::assertStringContainsString('1 topics were unlisted in Discourse; here they await approval, so only moderators see them.', $output);
        $deleted = $this->thread($this->mapped('thread', 16));
        self::assertSame(['deleted', $this->mapped('user', 3)], [$deleted['state'], (int) $this->scalar("SELECT user_id FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$deleted['id']])]);
        self::assertSame('Uncategorized', $this->scalar('SELECT title FROM nodes WHERE id = ?', [$this->thread($this->mapped('thread', 17))['node_id']]));
        // Personal messages are conversations; a small action ("closed the topic") is no post.
        self::assertSame([0, 0], [$this->mapped('thread', 20), $this->mapped('post', 104)]);

        $first = $this->post(101);
        self::assertSame(DiscourseFixture::NOW - 500_000, (int) $first['created_at']);
        $diagram = (int) $this->scalar("SELECT id FROM attachments WHERE content_type = 'post' AND content_id = ?", [$first['id']]);
        self::assertSame("I want to install **PHP 8.6** on Debian. Here is my setup:\n\n[attach={$diagram}]\n\n```\nsudo apt install php8.6 [quote]\n```", $first['message']);
        self::assertSame(['diagram.png', $this->mapped('user', 2)], [$this->scalar('SELECT filename FROM attachments WHERE id = ?', [$diagram]), (int) $this->scalar('SELECT user_id FROM attachments WHERE id = ?', [$diagram])]);

        // Quotes name the post here; files become attachments, emoji Discourse knows by name are emoji.
        $answer = $this->post(102);
        $manual = (int) $this->scalar("SELECT id FROM attachments WHERE content_type = 'post' AND content_id = ?", [$answer['id']]);
        self::assertSame(
            "[quote=\"jane_doe\" post={$first['id']}]\nI want to install **PHP 8.6** on Debian.\n[/quote]\n\nUse the packages. See [attach={$manual}] @jane_doe :slight_smile:",
            $answer['message'],
        );
        self::assertStringContainsString('<blockquote', $answer['message_html']);
        self::assertSame('manual.pdf', $this->scalar('SELECT filename FROM attachments WHERE id = ?', [$manual]));
        $edited = $this->post(103);
        self::assertSame([1, $this->mapped('user', 2), DiscourseFixture::NOW - 470_000, 'Thanks! That worked :tada:'], [
            (int) $edited['edit_count'], (int) $edited['last_edit_user_id'], (int) $edited['last_edit_at'], $edited['message'],
        ]);
        self::assertSame('moderated', $this->post(105)['state']);
        self::assertStringContainsString('1 whispers (posts only staff saw) await approval here, so only moderators see them.', $output);

        // The topic's poll is its thread's; a second stays a list of its options.
        self::assertSame("We released **2.0**.\n\n**Which features?**\n* Search\n* Tags", $this->post(111)['message']);
        self::assertSame("Congrats!\n\n[spoiler=\"Changelog\"]\n- Faster\n- Smaller\n[/spoiler]\n\nSee you.", $this->post(112)['message']);
        $photo = (int) $this->scalar("SELECT id FROM attachments WHERE content_type = 'post' AND content_id = ?", [$this->post(121)['id']]);
        self::assertSame(
            "<https://example.org/welcome>\n\nWelcome everyone! Read the **rules** `Ctrl`.\n\n[spoiler=\"Spoiler\"]\nThe cake is a lie.\n[/spoiler]\n\n"
                . "Meeting: 2025-01-15 10:00 (Europe/Berlin)\n\n[attach={$photo}] ![cloud](https://bucket.s3.example.com/original/1X/{$this->fixture->sha1['s3']}.png)",
            $this->post(121)['message'],
        );
        // A file that is gone stays a link to where it was; the long address of a file is an attachment too.
        $copy = (int) $this->scalar("SELECT id FROM attachments WHERE content_type = 'post' AND content_id = ?", [$this->post(122)['id']]);
        self::assertSame("**Bold** and a file that is gone ![gone]({$this->fixture->url('gone')}) and [attach={$copy}]", $this->post(122)['message']);
        self::assertMatchesRegularExpression('/Attachment files missing\s+1/', $output);
        self::assertSame(['deleted', 'moderated', 'visible'], [$this->post(123)['state'], $this->post(124)['state'], $this->post(125)['state']]);
        self::assertStringContainsString('1 wiki posts are ordinary posts here: their authors and moderators can edit them.', $output);
        // Mentions of members are theirs; of a group or a member that is gone, words.
        self::assertSame('Thanks @Max and \@Unknown_User and \@beta-testers.', $this->post(126)['message']);
        self::assertSame("* Tea\n* Coffee", $this->post(181)['message']);
        // And one in a personal message.
        self::assertSame(5, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
    }

    private function assertPollsAndReactions(string $output): void
    {
        $release = $this->mapped('thread', 11);
        $poll = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$release]) ?? [];
        self::assertSame(['What do you think?', 1, 3, 0, 'after_vote', 1], [
            $poll['question'], (int) $poll['max_choices'], (int) $poll['voter_count'], (int) $poll['close_at'], $poll['results'], (int) $poll['change_vote'],
        ]);
        self::assertSame([['Great', 2], ['Fine 👍', 1], ['Bad & ugly', 0]], array_map(
            static fn (array $row): array => [$row['label'], (int) $row['vote_count']],
            static::$db->select('SELECT label, vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$release]),
        ));
        // A closed poll without a title asks what its topic asks; results only staff saw are shown once it closed.
        $feedback = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$this->mapped('thread', 14)]) ?? [];
        self::assertSame(['Beta feedback', DiscourseFixture::NOW - 300_000, 'after_close', 1], [
            $feedback['question'], (int) $feedback['close_at'], $feedback['results'], (int) $feedback['voter_count'],
        ]);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM polls'));
        self::assertStringContainsString('1 polls stay in their posts as lists of their options: a thread here has one poll, and their topics had another before them.', $output);
        self::assertStringContainsString('1 ranked-choice polls stay in their posts as lists of their options: the board\'s polls do not rank.', $output);
        self::assertStringContainsString('1 polls showed their results only to staff; here everyone sees them once the poll has closed.', $output);

        // Likes are the board's ❤️ (not for one's own post, not taken back); discourse-reactions where the board has the emoji.
        // (By title: MariaDB tells emoji apart from text, not from each other.)
        [$love, $haha, $fire] = array_map(fn (string $emoji): int => (int) $this->scalar('SELECT id FROM reactions WHERE title = ?', [$emoji]), ['Love', 'Haha', 'Fire']);
        $post = fn (int $old): int => (int) $this->post($old)['id'];
        $user = fn (int $old): int => $this->mapped('user', $old);
        $expected = [
            "{$post(101)}:{$user(4)}:{$love}", "{$post(102)}:{$user(2)}:{$love}", "{$post(102)}:{$user(3)}:{$love}",
            "{$post(111)}:{$user(2)}:{$haha}", "{$post(112)}:{$user(4)}:{$fire}",
        ];
        $reactions = array_map(
            static fn (array $row): string => "{$row['post_id']}:{$row['user_id']}:{$row['reaction_id']}",
            static::$db->select('SELECT post_id, user_id, reaction_id FROM post_reactions'),
        );
        sort($expected);
        sort($reactions);
        self::assertSame($expected, $reactions);
        self::assertStringContainsString('Reactions the board has no emoji for were left out (likes among them are likes here): clap.', $output);
    }

    private function assertConversations(string $output): void
    {
        // Between two members, with who has read what.
        $conversation = $this->row('SELECT * FROM conversations WHERE id = ?', [$this->mapped('conversation', 20)]) ?? [];
        self::assertSame(['Hi Max', $this->mapped('user', 2), 1, 2], [
            $conversation['title'], (int) $conversation['starter_user_id'], (int) $conversation['reply_count'], (int) $conversation['participant_count'],
        ]);
        $map = $this->conversationFile((int) $conversation['id']);
        self::assertSame(
            ['Hi Max, are you coming on Friday?', 'Yes! Here is the map: [attach=' . $map['id'] . ']'],
            static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY id', [$conversation['id']]),
        );
        self::assertSame([0, 1], array_map(fn (int $member): int => (int) $this->scalar(
            'SELECT is_unread FROM conversation_participants WHERE conversation_id = ? AND user_id = ?',
            [$conversation['id'], $this->mapped('user', $member)],
        ), [2, 4]));

        // Sent to a group: its members take part. Discobot's greeting had one member only.
        $group = $this->mapped('conversation', 21);
        $participants = array_map(intval(...), static::$db->column('SELECT user_id FROM conversation_participants WHERE conversation_id = ? ORDER BY user_id', [$group]));
        $expected = [$this->mapped('user', 2), $this->mapped('user', 3)];
        sort($expected);
        self::assertSame($expected, $participants);
        self::assertStringContainsString('Messages sent to a group now have the members of that group as participants.', $output);
        self::assertSame(0, $this->mapped('conversation', 22));
        self::assertStringContainsString('1 personal messages were left out: fewer than two members took part', $output);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM conversations'));
    }

    private function assertFollowsAndBookmarks(): void
    {
        $user = fn (int $old): int => $this->mapped('user', $old);
        // Watched topics notify by e-mail unless the member turned e-mails off; tracking is not watching.
        $watches = array_map(
            static fn (array $row): string => "{$row['user_id']}:{$row['thread_id']}:{$row['notify_email']}",
            static::$db->select('SELECT user_id, thread_id, notify_email FROM thread_watches ORDER BY user_id'),
        );
        $expected = ["{$user(2)}:{$this->mapped('thread', 10)}:1", "{$user(4)}:{$this->mapped('thread', 12)}:0"];
        sort($expected);
        sort($watches);
        self::assertSame($expected, $watches);
        // Watching a category, or its first posts, is watching the forum; a muted category is an ignored forum,
        // unless the member watches a category inside it.
        $nodes = array_map(
            static fn (array $row): string => "{$row['user_id']}:{$row['node_id']}:{$row['notify_email']}",
            static::$db->select('SELECT user_id, node_id, notify_email FROM node_watches'),
        );
        $expected = ["{$user(2)}:{$this->mapped('forum', 4)}:1", "{$user(2)}:{$this->mapped('forum', 6)}:1", "{$user(4)}:{$this->mapped('forum', 2)}:0"];
        sort($expected);
        sort($nodes);
        self::assertSame($expected, $nodes);
        self::assertSame(
            ["{$user(3)}:{$this->mapped('forum', 3)}"],
            array_map(static fn (array $row): string => "{$row['user_id']}:{$row['node_id']}", static::$db->select('SELECT user_id, node_id FROM node_ignores')),
        );
        // A watched tag is followed; a tag only staff saw is not.
        self::assertSame(['install'], static::$db->column('SELECT t.name FROM tag_watches w INNER JOIN tags t ON t.id = w.tag_id WHERE w.user_id = ?', [$user(2)]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM tag_watches'));

        // Bookmarks of posts, and (since Discourse 2.9) of topics: of their first posts here; not of chat messages.
        $bookmarks = array_map(
            static fn (array $row): string => "{$row['user_id']}:{$row['post_id']}",
            static::$db->select('SELECT user_id, post_id FROM bookmarks'),
        );
        $expected = ["{$user(2)}:{$this->post(102)['id']}", "{$user(4)}:{$this->post(101)['id']}"];
        sort($expected);
        sort($bookmarks);
        self::assertSame($expected, $bookmarks);
        // Ignoring that has not run out.
        self::assertSame([[$user(4), $user(6)]], array_map(
            static fn (array $row): array => [(int) $row['user_id'], (int) $row['ignored_user_id']],
            static::$db->select('SELECT user_id, ignored_user_id FROM user_ignores'),
        ));
    }

    /**
     * @return list<string>
     */
    private function groupsOf(int $member): array
    {
        $titles = array_map(strval(...), static::$db->column(
            'SELECT g.title FROM user_groups g INNER JOIN user_group_members m ON m.group_id = g.id WHERE m.user_id = ? ORDER BY g.title',
            [$this->mapped('user', $member)],
        ));
        sort($titles);
        return $titles;
    }

    /**
     * @return list<string>
     */
    private function tagsOf(int $topic): array
    {
        $names = array_map(strval(...), static::$db->column(
            'SELECT t.name FROM tags t INNER JOIN thread_tags tt ON tt.tag_id = t.id WHERE tt.thread_id = ?',
            [$this->mapped('thread', $topic)],
        ));
        sort($names);
        return $names;
    }
}
