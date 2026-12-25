<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\Connection;
use Inferno\Settings\Setting;
use Inferno\Tests\Support\TestDatabase;
use Inferno\Tests\Support\VanillaFixture;
use Inferno\User\SystemGroup;
use Override;

final class VanillaImportTest extends ImportTestCase
{
    private VanillaFixture $fixture;
    /** @var list<string>|null where the forum's database is, if not in the fixture's file */
    private ?array $source = null;

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = VanillaFixture::create();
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
        return 'vanilla';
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
        return $this->source ?? parent::sourceOptions();
    }

    /**
     * @return array<string, mixed> the opening post of a discussion
     */
    private function opener(int $oldId): array
    {
        return $this->row('SELECT * FROM posts WHERE id = ?', [$this->mapped('opener', $oldId)]) ?? self::fail("Discussion {$oldId} has no opening post.");
    }

    /**
     * @return array<string, mixed>
     */
    private function discussion(int $oldId): array
    {
        return $this->row('SELECT * FROM threads WHERE id = ?', [$this->mapped('thread', $oldId)]) ?? self::fail("Discussion {$oldId} was not imported.");
    }

    public function testImportsMembersWithTheirPasswordsRolesAndProfiles(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertMembers($output);
    }

    private function assertMembers(string $output): void
    {
        self::assertStringContainsString('Import complete.', $output);
        self::assertStringNotContainsString('top-secret-value', $output);

        // The name was taken by the board's own administrator, whose old account is another one.
        $founder = $this->member(1);
        self::assertSame(['Admin 2', SystemGroup::Administrator->value], [$founder['username'], (int) $founder['primary_group_id']]);
        self::assertSame(1, $this->mapped('user', 10));

        $jane = $this->member(2);
        self::assertSame(['jane', 'jane@old.example', 'Europe/Berlin', 'Hamburg', 'Night owl'], [$jane['username'], $jane['email'], $jane['timezone'], $jane['location'], $jane['custom_title']]);
        self::assertSame(["Hello.\nI like tents & stars.", '**Cheers**, jane'], [$jane['about'], $jane['signature']]);
        self::assertSame([1_577_934_245, 1_699_948_800], [(int) $jane['created_at'], (int) $jane['last_activity_at']]);
        self::assertSame(1, (int) $jane['avatar_version']);
        self::assertFileExists($this->fixture->directory . '/target/public/data/avatars/0/' . $jane['id'] . '-lg.webp');
        $friends = (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Friends & family' AND description = 'People we know.'");
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$jane['id'], $friends]));
        self::assertSame((int) $founder['id'], (int) $this->scalar('SELECT inviter_user_id FROM invited_members WHERE user_id = ?', [$jane['id']]));

        self::assertSame('America/New_York', $this->member(3)['timezone']);
        self::assertSame(['email_pending', 'moderated', 'valid'], [$this->member(4)['state'], $this->member(5)['state'], $this->member(6)['state']]);
        self::assertSame([0, 0], [$this->mapped('user', 7), $this->mapped('user', 8)]);
        self::assertSame([$this->mapped('user', 6)], array_map(intval(...), static::$db->column('SELECT user_id FROM bans')));

        // A password nobody hashed is not taken over.
        self::assertSame('', $this->member(9)['password_hash']);
        self::assertMatchesRegularExpression('/Members who must set a new password\s+1\b/', $output);

        self::assertStringContainsString('Members of "Editors" could use Vanilla\'s dashboard', $output);
        self::assertStringContainsString('To give somebody more, take them out of the group: Restricted (', $output);
        self::assertStringContainsString('Facebook (1)', $output);
        self::assertMatchesRegularExpression('/Rules that ban IP addresses, left behind\s+1\b/', $output);

        // phpass, bcrypt and MD5 hashes keep working and become the board's own on sign-in.
        $this->newClient()->login('jane', 'Jane-pass-1234')->assertRedirect('/');
        self::assertStringStartsWith('$argon2id$', $this->member(2)['password_hash']);
        $this->newClient()->login('Max Mustermann', 'Max-pass-1234')->assertRedirect('/');
        $this->newClient()->login('Max Mustermann', 'wrong-password')->assertRedirect('/login');
    }

    public function testImportsCategoriesWithTheirPermissions(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertForums();
    }

    private function assertForums(): void
    {
        $nodes = [];
        foreach (static::$db->select('SELECT * FROM nodes ORDER BY id') as $row) {
            $nodes[(string) $row['title']] = $row;
        }
        self::assertSame(['Archive', 'Community', 'General', 'Ideas', 'Lounge', 'Support'], (static function (array $titles): array {
            sort($titles);
            return $titles;
        })(array_keys($nodes)));
        self::assertSame(['category', 'forum', 'forum'], [$nodes['Community']['node_type'], $nodes['General']['node_type'], $nodes['Support']['node_type']]);
        self::assertSame([(int) $nodes['Community']['id'], (int) $nodes['General']['id']], [(int) $nodes['Lounge']['parent_id'], (int) $nodes['Support']['parent_id']]);
        self::assertSame('Everything & more', $nodes['General']['description']);
        self::assertSame(['questions', 'suggestions'], [$nodes['Support']['forum_mode'], $nodes['Ideas']['forum_mode']]);
        self::assertSame([1, 0], [(int) $nodes['General']['allow_posting'], (int) $nodes['Archive']['allow_posting']]);

        // Guests read the open categories; the lounge is for the role that has permissions there.
        $guest = $this->newClient();
        $this->page($guest, '/threads/' . $this->mapped('thread', 1))->assertOk()->assertSee('Camping &amp; stars');
        $guest->get('/forums/' . $nodes['Lounge']['id'])->assertStatus(404);
        $max = $this->newClient();
        $max->login('Max Mustermann', 'Max-pass-1234');
        $max->get('/forums/' . $nodes['Lounge']['id'])->assertStatus(404);
        $jane = $this->newClient();
        $jane->login('jane', 'Jane-pass-1234');
        $this->page($jane, '/threads/' . $this->mapped('thread', 5))->assertOk()->assertSee('In the lounge')->assertSee('name="message"');
        // Her role may reply there, but not start discussions.
        $jane->get('/forums/' . $nodes['Lounge']['id'] . '/post-thread')->assertStatus(403);
    }

    public function testImportsProfileFieldsAndIgnoredMembers(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame([
            "Tent & tarp: choice, everyone, required [Dome|It's a tunnel]", 'Vegetarian: choice, everyone [Yes|No]', 'Remarks: text, staff', 'Pitch: choice, everyone [Sun|Shade]', 'Motto: text, everyone',
        ], $this->profileFields());
        self::assertSame(['Tent & tarp' => "It's a tunnel", 'Vegetarian' => 'Yes', 'Remarks' => 'Pays & leaves', 'Motto' => 'Early to bed'], $this->answers(2));
        self::assertSame([['Pitch' => 'Shade'], [3]], [$this->answers(3), $this->others('user_ignores', 2)]);
        // Nothing of the configuration but what the import needs is read, let alone shown.
        self::assertStringNotContainsString('top-secret-value', $output);
    }

    public function testImportsWhatTheTeamKnewAndDecided(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        [$first, $second] = $this->warningsOf(3);
        self::assertSame(['Please stay **calm**.', 'Again'], [$first['reason'], $second['reason']]);
        self::assertSame(['In Vanilla it counted 3 points.', 'In Vanilla it counted 1 point.', 'Former member'], [$first['note'] ?? '', $second['note'] ?? '', $second['by']]);
        self::assertNotSame('', $first['about'] ?? '');
        self::assertCount(1, $this->notesOf(3));
        self::assertStringEndsWith(': Knows Mira', $this->notesOf(3)[0]);
        self::assertSame([0 => 'Newcomer', 50 => 'Senior & wise'], $this->titleLadder());
        self::assertMatchesRegularExpression('/Ranks that took more than posts, left behind\s+2\b/', $output);
        self::assertSame([['Boss'], ['spam.example']], [$this->addedLines(Setting::ReservedUsernames), $this->addedLines(Setting::BlockedEmailDomains)]);
    }

    public function testImportsProfileFieldsOfLaterVersions(): void
    {
        $db = $this->fixture->connection();
        $db->execute('CREATE TABLE GDN_profileField (apiName TEXT PRIMARY KEY, label TEXT, description TEXT, dataType TEXT, formType TEXT, visibility TEXT, dropdownOptions TEXT, registrationOptions TEXT, sort INTEGER, enabled INTEGER)');
        foreach ([
            ['Tent', 'Your tent', 'Which kind?', 'text', 'dropdown', 'public', '["Dome","It\'s a tunnel"]', 'required', 2, 1], ['Vegetarian', 'No meat', '', 'boolean', 'checkbox', 'private', null, 'optional', 1, 1],
            ['Remarks', 'Remarks', '', 'text', 'text', 'internal', null, 'hidden', 3, 1], ['Motto', 'Motto', '', 'text', 'text-multiline', 'public', null, 'optional', 4, 1],
        ] as $field) {
            $db->insert('GDN_profileField', array_combine(['apiName', 'label', 'description', 'dataType', 'formType', 'visibility', 'dropdownOptions', 'registrationOptions', 'sort', 'enabled'], $field), idColumn: null);
        }
        [, $output] = $this->import();
        self::assertSame(['No meat: choice, staff [Yes|No]', "Your tent: choice, everyone, required [Dome|It's a tunnel]", 'Motto: textarea, everyone', 'Pitch: choice, everyone [Sun|Shade]'], $this->profileFields());
        self::assertSame(['No meat' => 'Yes', 'Your tent' => "It's a tunnel", 'Motto' => 'Early to bed'], $this->answers(2));
        self::assertStringContainsString('Profile fields that only the staff saw in Vanilla were left out, since members see everything in their own profile here: Remarks.', $output);
    }

    public function testNobodyMayDoMoreThanBefore(): void
    {
        self::assertSame(0, $this->import()[0]);
        $general = (int) $this->scalar("SELECT old_id FROM import_map m INNER JOIN nodes n ON n.id = m.new_id WHERE m.content_type = 'forum' AND n.title = 'General'");
        // The one role of a member could read nothing.
        self::assertSame(['', 'all'], [$this->reads('restricted', $general), $this->reads('Max Mustermann', $general)]);
    }

    public function testWhatWaitedForApprovalDoesSoHere(): void
    {
        self::assertSame(1, $this->fixture->connection()->execute('UPDATE GDN_Permission SET "Vanilla.Approval.Require" = 1 WHERE RoleID = 8 AND JunctionID IS NULL'));
        self::assertSame(0, $this->import()[0]);
        $this->createMember('Reader');
        $general = (int) $this->scalar("SELECT old_id FROM import_map m INNER JOIN nodes n ON n.id = m.new_id WHERE m.content_type = 'forum' AND n.title = 'General'");
        $lounge = (int) $this->scalar("SELECT old_id FROM import_map m INNER JOIN nodes n ON n.id = m.new_id WHERE m.content_type = 'forum' AND n.title = 'Lounge'");
        self::assertSame(['t?r?', ''], [$this->writes('Reader', $general), $this->writes('Reader', $lounge)]);
        // Her other role wrote freely, so she does.
        self::assertSame(['tr', 'r'], [$this->writes('jane', $general), $this->writes('jane', $lounge)]);
    }

    public function testAPrivateCommunityStaysPrivate(): void
    {
        $this->fixture->configure(private: true);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('guests see none of the imported forums', $output);
        $this->newClient()->get('/threads/' . $this->mapped('thread', 1))->assertStatus(404);
        $max = $this->newClient();
        $max->login('Max Mustermann', 'Max-pass-1234');
        $this->page($max, '/threads/' . $this->mapped('thread', 1))->assertOk();
    }

    public function testWithoutItsDirectoryTheReportSaysWhatIsUnknownAndMissing(): void
    {
        [$code, $output] = $this->import(['--path=']);
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Whether guests could read the forum stands in Vanilla\'s conf/config.php', $output);
        self::assertStringContainsString('Avatars were not imported', $output);
        self::assertStringContainsString('Files in posts and conversations were not imported', $output);
        self::assertStringContainsString('/uploads/FileUpload/ab/photo.png', (string) $this->opener(1)['message']);
    }

    public function testImportsDiscussionsAndCommentsInEveryFormat(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertDiscussionsAndComments($output);
    }

    private function assertDiscussionsAndComments(string $output): void
    {
        $camping = $this->discussion(1);
        self::assertSame(['Camping & stars', 55, 1, 0, 0], [$camping['title'], (int) $camping['view_count'], (int) $camping['is_sticky'], (int) $camping['is_locked'], (int) $camping['is_sunk']]);
        self::assertSame(2, (int) $camping['reply_count']);
        $opener = $this->opener(1);
        $photo = $this->row('SELECT * FROM attachments WHERE content_type = ? AND content_id = ?', ['post', $opener['id']]) ?? self::fail('No photo.');
        self::assertSame("Hi **all**, hi @\"Max Mustermann\"\nsecond line [attach={$photo['id']}]", $opener['message']);
        self::assertSame(['Holiday.png', $this->mapped('user', 2)], [$photo['filename'], (int) $photo['user_id']]);
        self::assertFileExists($this->fixture->directory . '/target/storage/attachments/' . $photo['storage_key']);
        self::assertSame([1, 1, '203.0.113.9'], [(int) $opener['edit_count'], (int) $opener['last_edit_user_id'], $opener['ip']]);

        self::assertSame("[quote=\"jane\" post={$opener['id']}]\nHi all\n[/quote]\n\n**Great** 🙂", $this->post(1)['message']);
        $second = $this->post(2);
        $list = (int) $this->scalar("SELECT id FROM attachments WHERE content_type = 'post' AND content_id = ?", [$second['id']]);
        self::assertSame("[quote=\"Max Mustermann\" post={$this->mapped('post', 1)}]\nGreat\n[/quote]\n\nThe list: [attach={$list}]", $second['message']);

        // A question with the answer that solved it.
        $stove = $this->discussion(2);
        self::assertSame(['question', $this->mapped('post', 3), 'Which \*one\* is best?'], [$stove['thread_type'], (int) $stove['solution_post_id'], $this->opener(2)['message']]);
        self::assertSame(['The *small* one.', 0, 'Former member'], [$this->post(3)['message'], (int) $this->post(4)['user_id'], $this->post(4)['username']]);

        // A file the answer has, but does not name in its text, stands below it.
        self::assertSame(1, (int) $this->post(3)['attach_count']);
        $this->page($this->newClient(), '/threads/' . $stove['id'])->assertOk()->assertSee('Stoves.txt');

        // In the lounge: an image from the editor, a quoted discussion, a sunk thread.
        $lounge = $this->opener(5);
        $shot = $this->row("SELECT * FROM attachments WHERE content_type = 'post' AND content_id = ?", [$lounge['id']]) ?? self::fail('No image.');
        self::assertSame("Look at this:\n[attach={$shot['id']}]\n\n[quote=\"jane\" post={$opener['id']}]\nHello **there**\n[/quote]\n\nNice, @\"Max Mustermann\"!", $lounge['message']);
        self::assertSame(['My tent.png', 1], [$shot['filename'], (int) $this->discussion(5)['is_sunk']]);
        self::assertSame('Warm **in** here', $this->post(6)['message']);

        $old = $this->discussion(9);
        self::assertSame([1, 'Former member', "# Then\n\n- one\n- two"], [(int) $old['is_locked'], $old['username'], $this->opener(9)['message']]);

        // Tags members gave; those of reactions and statuses are none.
        self::assertSame(['How to', 'Release'], static::$db->column('SELECT t.name FROM thread_tags tt INNER JOIN tags t ON t.id = tt.tag_id WHERE tt.thread_id = ? ORDER BY t.name', [$camping['id']]));
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM tags'));

        self::assertSame([0, 0, 0], [$this->mapped('thread', 8), $this->mapped('thread', 10), $this->mapped('post', 5)]);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM threads WHERE title = 'For members of the club'"));
        self::assertMatchesRegularExpression('/Threads of private social groups, left out\s+1\b/', $output);
        self::assertMatchesRegularExpression('/Threads in categories that no longer exist\s+1\b/', $output);
        self::assertMatchesRegularExpression('/Attachment files missing\s+1\b/', $output);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM attachments WHERE content_id = 0"));

        $page = $this->page($this->newClient(), '/threads/' . $camping['id']);
        $page->assertOk()->assertSee('<strong>all</strong>')->assertSee('/attachments/' . $photo['id']);
    }

    public function testImportsIdeasPollsAndReactions(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertIdeasPollsAndReactions($output);
    }

    private function assertIdeasPollsAndReactions(string $output): void
    {
        $idea = $this->discussion(4);
        self::assertSame(['suggestion', 'planned', 2], [$idea['thread_type'], $idea['suggestion_status'], (int) $idea['vote_count']]);
        self::assertSame("One for\nrain.", $this->opener(4)['message']);
        self::assertSame([1, $this->mapped('user', 3)], array_map(intval(...), static::$db->column('SELECT user_id FROM thread_votes WHERE thread_id = ? ORDER BY user_id', [$idea['id']])));

        $poll = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$this->mapped('thread', 6)]) ?? self::fail('No poll.');
        self::assertSame(['Which weekend?', 1], [$poll['question'], (int) $poll['max_choices']]);
        $this->assertPollsAreMarked();
        self::assertSame(['The first' => 1, 'The second' => 1], array_map(intval(...), static::$db->pairs('SELECT label, vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order, id', [$poll['thread_id']])));

        // Looked up here: MariaDB takes one emoji for another.
        $reactions = array_map(intval(...), static::$db->pairs('SELECT emoji, id FROM reactions'));
        [$like, $laugh] = [$reactions['👍'], $reactions['😂']];
        self::assertSame(
            [[$this->mapped('opener', 1), $this->mapped('user', 3), $like], [$this->mapped('post', 1), $this->mapped('user', 2), $laugh]],
            array_map(static fn (array $row): array => array_map(intval(...), array_values($row)), static::$db->select('SELECT post_id, user_id, reaction_id FROM post_reactions ORDER BY post_id')),
        );
        // One against a post, and a vote against an idea.
        self::assertMatchesRegularExpression('/Reactions against a post or without a counterpart here\s+2\b/', $output);
    }

    public function testAForumWithoutATablePrefixKeepsItsPrivateGroupsPrivate(): void
    {
        // Without one, a table is called "Group", a word that databases reserve.
        $db = $this->fixture->connection();
        foreach ($db->strings("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'GDN\\_%' ESCAPE '\\'") as $table) {
            $db->execute("ALTER TABLE {$table} RENAME TO \"" . substr($table, 4) . '"');
        }
        [$code, $output] = $this->import(['--prefix=']);
        self::assertSame(0, $code, $output);
        self::assertGreaterThan(0, $this->mapped('thread', 1));
        self::assertSame(0, $this->mapped('thread', 10), 'A discussion of a private group came over, where everybody can read it.');
    }

    /** A thread says that it has a poll exactly when it has one: some of the old polls had nothing to choose from. */
    private function assertPollsAreMarked(): void
    {
        $marked = array_keys(array_filter(static::$db->pairs('SELECT id, has_poll FROM threads')));
        self::assertNotSame([], $marked);
        self::assertEqualsCanonicalizing(static::$db->ints('SELECT thread_id FROM polls'), $marked);
    }

    public function testImportsWhatFreePluginsKept(): void
    {
        $this->fixture->plugins();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertPlugins($output);
    }

    private function assertPlugins(string $output): void
    {
        $poll = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$this->mapped('thread', 9)]) ?? self::fail('No poll.');
        self::assertSame(['Tea & cake?', 2], [$poll['question'], (int) $poll['voter_count']]);
        $this->assertPollsAreMarked();
        self::assertMatchesRegularExpression('/Further questions of polls, left out\s+1\b/', $output);
        // Three against a post (one each of the forum's own, Yaga's and Kudos), one against an idea, and one to a profile post.
        self::assertMatchesRegularExpression('/Reactions against a post or without a counterpart here\s+5\b/', $output);

        $given = [];
        foreach (static::$db->select('SELECT pr.post_id, pr.user_id, r.emoji FROM post_reactions pr INNER JOIN reactions r ON r.id = pr.reaction_id') as $row) {
            $given[(int) $row['post_id']][(int) $row['user_id']] = $row['emoji'];
        }
        // Yaga's "Bravo" gave points, so it was meant well; "Kudos" on a discussion and on a comment.
        self::assertSame('👍', $given[$this->mapped('post', 2)][1] ?? null);
        self::assertSame('👍', $given[$this->mapped('opener', 1)][1] ?? null);
        self::assertSame([$this->mapped('user', 2) => '👍'], $given[$this->mapped('post', 4)] ?? null);
    }

    public function testImportsConversationsProfilesAndWatches(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertConversationsProfilesAndWatches();
    }

    private function assertConversationsProfilesAndWatches(): void
    {
        [$jane, $max] = [$this->mapped('user', 2), $this->mapped('user', 3)];
        $plans = $this->mapped('conversation', 1);
        self::assertSame('Plans', $this->scalar('SELECT title FROM conversations WHERE id = ?', [$plans]));
        self::assertSame(['Are you *coming*?', "Yes! See [attach={$this->conversationFile($plans)['id']}]."], static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY id', [$plans]));
        self::assertSame('Packing.txt', $this->conversationFile($plans)['filename']);
        self::assertStringStartsWith('One more thing about the stove', (string) $this->scalar('SELECT title FROM conversations WHERE id = ?', [$this->mapped('conversation', 2)]));
        self::assertSame(0, $this->mapped('conversation', 3));
        $client = $this->newClient();
        $client->login('jane', 'Jane-pass-1234');
        $this->page($client, '/conversations/' . $plans)->assertOk()->assertSee('Packing.txt');
        $client->get('/conversations')->assertOk()->assertSee('Plans')->assertDontSee('One more thing');

        // What stood on members' walls; the copy that told the member is none.
        $wall = static::$db->select('SELECT profile_user_id, user_id, username, message FROM profile_posts ORDER BY id');
        self::assertSame([
            [$jane, $max, 'Max Mustermann', 'Happy **birthday**, @jane!'],
            [$jane, $jane, 'jane', 'Off to the lake'],
            [$max, 0, 'Former member', 'Farewell'],
        ], array_map(static fn (array $row): array => [(int) $row['profile_user_id'], (int) $row['user_id'], $row['username'], $row['message']], $wall));

        // Bookmarks and followed categories, with an e-mail for those who wanted one.
        self::assertSame([[$jane, $this->mapped('thread', 2), 1], [$max, $this->mapped('thread', 1), 0]], array_map(
            static fn (array $row): array => array_map(intval(...), array_values($row)),
            static::$db->select('SELECT user_id, thread_id, notify_email FROM thread_watches ORDER BY user_id'),
        ));
        $watched = array_map(static fn (array $row): string => implode('-', array_map(strval(...), [$row['user_id'], $row['node_id'], (int) $row['notify_email']])), static::$db->select('SELECT user_id, node_id, notify_email FROM node_watches'));
        sort($watched);
        $expected = ["{$jane}-{$this->mapped('forum', 1)}-1", "{$max}-{$this->mapped('forum', 1)}-0", "{$max}-{$this->mapped('forum', 5)}-0"];
        sort($expected);
        self::assertSame($expected, $watched);
        self::assertSame([$this->mapped('forum', 2)], array_map(intval(...), static::$db->column('SELECT node_id FROM node_ignores WHERE user_id = ?', [$jane])));

        // Comments below the pages of another website.
        self::assertSame($this->mapped('thread', 7), (int) $this->scalar('SELECT thread_id FROM website_pages'));
        self::assertStringContainsString('https://blog.example', (string) $this->scalar('SELECT origins FROM websites'));
        self::assertSame('System', $this->opener(7)['username']);
    }

    public function testOldAddressesLeadToTheirNewPlaces(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);

        $guest = $this->newClient();
        $camping = '/threads/' . $this->mapped('thread', 1) . '/camping-stars';
        foreach ([
            '/discussion/1/camping-stars' => $camping, '/discussion/1/camping-stars/p2' => $camping, '/forum/discussion/1' => $camping, '/index.php?p=/discussion/1/camping-stars' => $camping,
            // It was moved: Vanilla left a discussion behind that only said so.
            '/discussion/3/camping-stars' => $camping,
            '/discussion/comment/2' => '/posts/' . $this->mapped('post', 2),
            '/categories/support-area' => '/forums/' . $this->mapped('forum', 2) . '/support',
            '/forum/categories/Support-Area/p2' => '/forums/' . $this->mapped('forum', 2) . '/support',
            '/profile/2/jane' => '/members/' . $this->mapped('user', 2) . '/jane', '/profile/jane' => '/members/' . $this->mapped('user', 2) . '/jane',
            '/profile/comments/3/Max%20Mustermann' => '/members/' . $this->mapped('user', 3) . '/max-mustermann', '/profile/discussions/Max%20Mustermann' => '/members/' . $this->mapped('user', 3) . '/max-mustermann',
            '/profile/3' => '/members/' . $this->mapped('user', 3) . '/max-mustermann',
            '/discussions/tagged/how-to' => '/tags/' . $this->scalar("SELECT id FROM tags WHERE name = 'How to'") . '/how-to',
            '/discussions/discussion/1' => $camping, '/old/forum/discussions/tagged/How-To' => '/tags/' . $this->scalar("SELECT id FROM tags WHERE name = 'How to'") . '/how-to',
            '/discussions' => '/whats-new', '/categories' => '/', '/index.php?p=/entry/signin' => '/',
        ] as $old => $new) {
            $response = $guest->get($old);
            self::assertSame([301, $new], [$response->status(), $response->header('Location')], $old);
        }
        // Nothing says whether something hidden exists.
        foreach (['/discussion/5/in-the-lounge', '/discussion/comment/6', '/categories/lounge', '/discussion/12345', '/discussion/8/lost', '/profile/nobody', '/discussions/tagged/none'] as $old) {
            $guest->get($old)->assertStatus(404);
        }
    }

    public function testAnInterruptedImportContinues(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $before = static::$db->select('SELECT (SELECT COUNT(*) FROM posts) AS posts, (SELECT COUNT(*) FROM users) AS users, (SELECT COUNT(*) FROM profile_posts) AS wall, (SELECT COUNT(*) FROM attachments) AS files, (SELECT COUNT(*) FROM post_reactions) AS reactions');
        // As if it had stopped before its last batch of comments.
        $last = $this->mapped('post', 7);
        static::$db->execute('DELETE FROM posts WHERE id = ?', [$last]);
        static::$db->execute("DELETE FROM import_map WHERE source = 'vanilla' AND content_type = 'post' AND old_id = 7");
        [$code, $output] = $this->import(['--continue']);
        self::assertSame(0, $code, $output);
        self::assertSame($before, static::$db->select('SELECT (SELECT COUNT(*) FROM posts) AS posts, (SELECT COUNT(*) FROM users) AS users, (SELECT COUNT(*) FROM profile_posts) AS wall, (SELECT COUNT(*) FROM attachments) AS files, (SELECT COUNT(*) FROM post_reactions) AS reactions'));
    }

    public function testImportsFromMariadb(): void
    {
        if (TestDatabase::engine() !== 'mysql') {
            self::markTestSkipped('The import from MariaDB runs with INFERNO_TEST_DB=mysql.');
        }
        // Vanilla's tables beside the board's, written outside the test's transaction for the import to see them.
        $credentials = TestDatabase::credentials();
        $vanilla = Connection::fromConfig(['driver' => 'mysql', ...$credentials]);
        try {
            $this->fixture->write($vanilla);
            $this->fixture->plugins($vanilla);
            $this->source = ['--db=mysql', "--db-host={$credentials['host']}", "--db-port={$credentials['port']}", "--db-name={$credentials['database']}", "--db-user={$credentials['username']}", "--db-pass={$credentials['password']}"];

            [$code, $output] = $this->import();
            self::assertSame(0, $code, $output);
            $this->assertDiscussionsAndComments($output);
            $this->assertMembers($output);
            $this->assertForums();
            $this->assertConversationsProfilesAndWatches();
            $this->assertPlugins($output);
        } finally {
            $this->fixture->drop($vanilla);
        }
    }

    public function testRefusesADatabaseThatIsNotVanillas(): void
    {
        [$code, $output] = $this->import(['--prefix=other_']);
        self::assertSame(1, $code);
        self::assertStringContainsString('is the table prefix "other_" right?', $output);
    }
}
