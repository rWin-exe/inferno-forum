<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\Connection;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Setting;
use Inferno\Tests\Support\TestDatabase;
use Inferno\Tests\Support\XenforoFixture;
use Inferno\User\SystemGroup;
use Override;

/** XenForo 2.3, and 1.5: tests named for XenForo 1 import a forum of its. */
final class XenforoImportTest extends ImportTestCase
{
    private XenforoFixture $fixture;
    /** @var list<string>|null where the forum's database is, when not in the fixture's file */
    private ?array $source = null;

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = XenforoFixture::create(first: str_contains($this->name(), 'Xenforo1'));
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
        return 'xenforo';
    }

    #[Override]
    protected function sourceOptions(): array
    {
        return $this->source ?? parent::sourceOptions();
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
        self::assertSame(['Miriam > Mira'], $this->formerNames());
        self::assertSame([[2, 'GitHub', '5839201', XenforoFixture::NOW - 99_998, 0]], $this->signInAccounts());
        self::assertStringContainsString('facebook', $output);

        // An import that goes on makes nothing twice.
        $before = $this->counts();
        self::assertSame(0, $this->import()[0]);
        self::assertSame($before, $this->counts());
    }

    public function testProfilesForMembersComeAlongWhereGuestsSeeNone(): void
    {
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries(SystemGroup::Guest->value, 0, [Permission::ViewProfiles->value => PermissionValue::Never] + $permissions->entries(SystemGroup::Guest->value));
        $permissions->rebuildAll();
        [, $output] = $this->import();
        self::assertSame(['https://waiting.example/', 'At home', 'Shy', [5, 6, 1970]], [$this->member(7)['website'], $this->member(7)['location'], $this->member(7)['about'], $this->birthday(7)]);
        self::assertSame(['Seen at' => 'Lake', 'Tent' => 'Dome', 'Notes' => 'Shy'], $this->answers(7));
        self::assertStringNotContainsString('not everybody could see', $output);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM profile_posts'));
    }

    public function testImportsForumsAndWhoMayDoWhatInThem(): void
    {
        [, $output] = $this->import();
        $this->assertForums($output);
        self::assertSame(['discussions', 'questions', 'suggestions', 'articles'], array_map(fn (int $forum): string => (string) $this->scalar('SELECT forum_mode FROM nodes WHERE id = ?', [$this->mapped('forum', $forum)]), [2, 7, 8, 9]));
        self::assertSame(['legal' => ['Legal & notice', "## Who we are\n\nMira, **Hamburg**", true]], $this->ownPages());
    }

    public function testNobodyMayDoMoreThanBefore(): void
    {
        $db = $this->fixture->connection();
        // Refused to friends of the team for good, and taken back from them, in the first forum.
        foreach ([['postReply', 'deny'], ['postThread', 'reset']] as $number => [$permission, $value]) {
            $db->insert('xf_permission_entry_content', [
                'permission_entry_id' => 900 + $number, 'content_type' => 'node', 'content_id' => 2, 'user_group_id' => 5, 'user_id' => 0, 'permission_group_id' => 'forum', 'permission_id' => $permission, 'permission_value' => $value,
            ], idColumn: null);
        }
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(['', 'all', 'tr'], [$this->writes('Mira', 2), $this->reads('Mira', 2), $this->writes('Lena', 2)]);
        self::assertStringContainsString('take them out of the group: Friends (General & more).', $output);
    }

    public function testImportsPrefixesThreadFieldsAndEveryKindOfThread(): void
    {
        [, $output] = $this->import();
        $this->assertPrefixes();
        $this->assertThreadFields();

        self::assertSame(['question', $this->mapped('post', 11)], array_values($this->threadRow(8, 'thread_type, solution_post_id')));
        self::assertSame([['suggestion', 'done', 2], ['suggestion', 'declined', 0]], array_map(fn (int $thread): array => array_values($this->threadRow($thread, 'thread_type, suggestion_status, vote_count')), [9, 10]));
        self::assertSame(['article'], array_values($this->threadRow(11, 'thread_type')));
        // Helpful answers; nobody finds their own helpful, and nothing is voted down here.
        self::assertSame([1, [$this->mapped('user', 2)]], [(int) $this->post(11)['vote_count'], static::$db->ints('SELECT user_id FROM post_votes WHERE post_id = ?', [$this->mapped('post', 11)])]);
        self::assertMatchesRegularExpression('/Votes against something, left out\s+1\b/', $output);
        self::assertSame([$this->mapped('thread', 11), $this->mapped('user', 1), XenforoFixture::NOW - 50, 'Come along'], array_values($this->row('SELECT * FROM featured_threads') ?? []));
        $this->page($this->client, '/threads/' . $this->mapped('thread', 11))->assertOk()->assertSee('It begins.');
    }

    public function testImportsThreadsAndPosts(): void
    {
        $this->import();
        $this->assertThreadsAndPosts();
        self::assertSame(['👍' => 1, '❤️' => 1], $this->reactionsTo(1));
        self::assertSame([], $this->reactionsTo(2));
    }

    public function testImportsConversationsAndProfilePosts(): void
    {
        [, $output] = $this->import();
        $this->assertConversationsAndProfilePosts($output);
    }

    public function testImportsWhatTheTeamKnewAndDecided(): void
    {
        [, $output] = $this->import();
        $this->assertTeam($output);
    }

    public function testImportsWhatMembersKeptForThemselves(): void
    {
        $this->import();
        // 7 is what a moved thread left behind, and leads to 1.
        self::assertSame([[2, 1, 1], [2, 7, 1], [3, 1, 0], [3, 7, 0]], $this->watches('thread'));
        self::assertSame([[2, 2, 1, 'message'], [3, 2, 0, 'thread']], $this->watches('node'));
        self::assertSame(['For the next storm', ''], static::$db->column('SELECT note FROM bookmarks WHERE user_id = ? AND post_id IN (?) ORDER BY created_at', [$this->mapped('user', 2), [$this->mapped('post', 11), $this->mapped('post', 14)]]));
    }

    public function testImportsXenforo1(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertMembers($output);
        $this->assertForums($output);
        $this->assertPrefixes();
        $this->assertThreadsAndPosts();
        $this->assertConversationsAndProfilePosts($output);
        $this->assertTeam($output);
        self::assertSame(['👍' => 1], $this->reactionsTo(1));
        self::assertSame([[2, 'GitHub', '5839201', XenforoFixture::NOW - 99_998, 0]], $this->signInAccounts());
        self::assertSame(['legal' => ['Legal & notice', "## Who we are\n\nMira, **Hamburg**", true]], $this->ownPages());
    }

    /** XenForo runs on MySQL and MariaDB alone. */
    public function testImportsFromMariadb(): void
    {
        if (TestDatabase::engine() !== 'mysql') {
            self::markTestSkipped('The import from MariaDB runs with INFERNO_TEST_DB=mysql.');
        }
        // XenForo's tables beside the board's, written outside the test's transaction for the import to see them.
        $credentials = TestDatabase::credentials();
        $xenforo = Connection::fromConfig(['driver' => 'mysql', ...$credentials]);
        try {
            $this->fixture->write($xenforo);
            $this->source = ['--db=mysql', "--db-host={$credentials['host']}", "--db-port={$credentials['port']}", "--db-name={$credentials['database']}", "--db-user={$credentials['username']}", "--db-pass={$credentials['password']}"];
            [$code, $output] = $this->import();
            self::assertSame(0, $code, $output);
            $this->assertMembers($output);
            $this->assertForums($output);
            $this->assertPrefixes();
            $this->assertThreadFields();
            $this->assertThreadsAndPosts();
            $this->assertConversationsAndProfilePosts($output);
            $this->assertTeam($output);
        } finally {
            $this->fixture->drop($xenforo);
        }
    }

    public function testOldAddressesLeadOn(): void
    {
        $this->import();
        [$thread, $forum, $member, $post] = ['/threads/' . $this->mapped('thread', 8), '/forums/' . $this->mapped('forum', 2), '/members/' . $this->mapped('user', 2), '/posts/' . $this->mapped('post', 11)];
        // The same numbers mean others here.
        self::assertNotSame([8, 11], [$this->mapped('thread', 8), $this->mapped('post', 11)]);
        foreach ([
            '/threads/how-do-i-pitch-it.8/' => $thread, '/threads/2021-review.8/page-2' => $thread, '/community/threads/how-do-i-pitch-it.8/' => $thread, '/threads/8/' => $thread, '/index.php?threads/how-do-i-pitch-it.8/' => $thread,
            '/threads/how-do-i-pitch-it.8/post-11' => $post, '/posts/11/' => $post, '/community/posts/11/' => $post, '/index.php?posts/11/' => $post,
            '/forums/general-more.2/' => $forum, '/categories/main.1/' => '/forums/' . $this->mapped('forum', 1), '/link-forums/shop.5/' => '/forums/' . $this->mapped('forum', 5),
            '/members/mira.2/' => $member, '/members/2/' => $member, '/attachments/tent-png.21/' => '/attachments/' . $this->mapped('attachment', 21), '/tags/first-steps/' => '/tags/' . $this->scalar("SELECT id FROM tags WHERE name = 'first steps'"),
        ] as $old => $new) {
            $location = $this->client->get($old)->assertStatus(301)->location();
            // An address with a slash at its end leads to the one without first.
            $location = str_ends_with($location, rtrim($old, '/')) ? $this->client->get(rtrim($old, '/'))->assertStatus(301)->location() : $location;
            self::assertMatchesRegularExpression('~' . preg_quote($new, '~') . '(?:/|$)~', $location, $old);
        }
        // What is hidden here is not confirmed, and the board's own addresses stay its own.
        $this->client->get('/threads/plans.4')->assertStatus(404);
        $this->client->get('/threads/nothing.999')->assertStatus(404);
        self::assertStringEndsWith('/posts/999', $this->client->get('/posts/999/')->assertStatus(301)->location());
        self::assertStringEndsWith('/legal', $this->client->get('/pages/legal/')->assertStatus(301)->location());
    }

    /** What this import knows of XenForo's tables, it knows from other tools: a column may be called otherwise. */
    public function testGoesOnWithoutWhatItCannotRead(): void
    {
        $xenforo = $this->fixture->connection();
        $xenforo->execute('ALTER TABLE xf_thread_question RENAME COLUMN solution_post_id TO answer_id');
        $xenforo->execute('ALTER TABLE xf_warning RENAME COLUMN notes TO remarks');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertMatchesRegularExpression('/Questions, suggestions and articles: this stayed behind, .*no such column: solution_post_id/', $output);
        self::assertStringContainsString('Warnings: this stayed behind, since the old forum keeps it in another way than the import knows. There is no "notes".', $output);
        self::assertSame([['discussion', 0], []], [array_values($this->threadRow(8, 'thread_type, solution_post_id')), $this->warningsOf(3)]);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM featured_threads'));

        // Once the import knows them, another run brings along what was missing.
        $xenforo->execute('ALTER TABLE xf_thread_question RENAME COLUMN answer_id TO solution_post_id');
        $xenforo->execute('ALTER TABLE xf_warning RENAME COLUMN remarks TO notes');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringNotContainsString('stayed behind', $output);
        self::assertSame(['question', $this->mapped('post', 11)], array_values($this->threadRow(8, 'thread_type, solution_post_id')));
        self::assertCount(2, $this->warningsOf(3));
    }

    public function testStopsWhereTheRestNeedsWhatItCannotRead(): void
    {
        $this->fixture->connection()->execute('ALTER TABLE xf_user_ban RENAME COLUMN end_date TO until');
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('Bans: the old forum keeps this in another way than the import knows. There is no "end_date".', $output);

        $this->fixture->connection()->execute('ALTER TABLE xf_user_ban RENAME COLUMN until TO end_date');
        self::assertSame(0, $this->import()[0]);
        self::assertSame(1, (int) $this->member(6)['is_banned']);
    }

    public function testRefusesOtherVersions(): void
    {
        $this->fixture->connection()->update('xf_option', ['option_value' => '2040010'], ['option_id' => 'currentVersionId']);
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('This is XenForo "2.4"', $output);
    }

    private function assertPrefixes(): void
    {
        self::assertSame(
            [['Solved!', 'green', [6]], ['Done', 'teal', [8]], ['Rejected', 'neutral', [8]]],
            array_map(fn (int $prefix): array => [
                $this->scalar('SELECT title FROM thread_prefixes WHERE id = ?', [$this->mapped('prefix', $prefix)]), $this->scalar('SELECT style FROM thread_prefixes WHERE id = ?', [$this->mapped('prefix', $prefix)]),
                static::$db->ints("SELECT m.old_id FROM node_prefixes n INNER JOIN import_map m ON m.new_id = n.node_id AND m.content_type = 'forum' WHERE n.prefix_id = ?", [$this->mapped('prefix', $prefix)]),
            ], [3, 4, 5]),
        );
        self::assertSame($this->mapped('prefix', 3), (int) $this->threadRow(3, 'prefix_id')['prefix_id']);
    }

    /** XenForo 2 */
    private function assertThreadFields(): void
    {
        self::assertSame(
            ['Price: number, required', 'Size: choice (How many sleep in it?) [One|Two or more]', 'Extras: choices [Pegs|Tarp|Lamp]', 'Bought: date'],
            array_map(static fn (array $field): string => "{$field['title']}: {$field['field_type']}" . ((bool) $field['is_required'] ? ', required' : '') . ((string) $field['description'] !== '' ? " ({$field['description']})" : '')
                . (($options = static::$db->column('SELECT title FROM thread_field_options WHERE field_id = ? ORDER BY display_order, id', [$field['id']])) !== [] ? ' [' . implode('|', $options) . ']' : ''), static::$db->select('SELECT * FROM thread_fields ORDER BY display_order, id')),
        );
        self::assertSame([$this->mapped('forum', 6)], static::$db->ints('SELECT DISTINCT node_id FROM thread_field_nodes'));
        // A day there never was is no answer.
        self::assertSame(
            ['Price: 49.9', 'Size: Two or more', 'Extras: Pegs', 'Extras: Lamp'],
            array_map(static fn (array $row): string => "{$row['title']}: " . ($row['chosen'] ?? $row['value']), static::$db->select(
                'SELECT f.title, v.value, o.title AS chosen FROM thread_field_values v INNER JOIN thread_fields f ON f.id = v.field_id LEFT JOIN thread_field_options o ON o.id = v.option_id AND v.option_id > 0 WHERE v.thread_id = ? ORDER BY f.display_order, o.display_order',
                [$this->mapped('thread', 3)],
            )),
        );
    }

    private function assertThreadsAndPosts(): void
    {
        self::assertSame(
            ['Welcome & <hello>!', $this->mapped('user', 2), 42, 1, 0, 1, 'visible'],
            array_values(array_map(static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value, $this->threadRow(1, 'title, user_id, view_count, is_sticky, is_locked, reply_count, state'))),
        );
        self::assertSame([0, 'A visitor', 1], array_values(array_map(static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value, $this->threadRow(2, 'user_id, username, is_locked'))));
        // One that was moved leads to it.
        self::assertSame($this->mapped('thread', 1), $this->mapped('thread', 7));
        self::assertSame(['deleted', 'moderated'], [$this->threadRow(5, 'state')['state'], $this->threadRow(6, 'state')['state']]);

        $file = $this->mapped('attachment', 21);
        self::assertSame(
            "Welcome to the **new** board 🙂 :camp:\n\n- one\n- two\n\n[attach={$file}] \\[B\\]as it is\\[/B\\] ||secret||\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ",
            $this->post(1)['message'],
        );
        self::assertSame(['tent.png', $this->post(1)['id'], 7], array_values($this->row('SELECT filename, content_id, view_count FROM attachments WHERE id = ?', [$file]) ?? []));
        $reply = $this->post(2);
        self::assertSame("[quote=\"Mira\" post={$this->mapped('post', 1)}]\nWelcome to the **new** board\n[/quote]\n\nThanks @Mira! `x`", $reply['message']);
        self::assertSame([2, XenforoFixture::NOW - 4000, $this->mapped('user', 1), 'Mind your tone', '2001:db8::2'], [(int) $reply['edit_count'], (int) $reply['last_edit_at'], (int) $reply['last_edit_user_id'], $reply['warning_note'], $reply['ip']]);
        self::assertSame(['192.0.2.1', 'moderated', 'Whoever left'], [$this->post(1)['ip'], $this->post(15)['state'], $this->post(15)['username']]);

        // What a post said, who had written that, and from when to when it did.
        self::assertSame(
            [['**Thank**', 'Jonas', XenforoFixture::NOW - 4880, XenforoFixture::NOW - 4500], ['Thanks', 'Jonas', XenforoFixture::NOW - 4500, XenforoFixture::NOW - 4000]],
            array_map(static fn (array $row): array => [(string) $row['message'], (string) $row['username'], (int) $row['created_at'], (int) $row['replaced_at']], static::$db->select('SELECT * FROM post_revisions WHERE post_id = ? ORDER BY id', [$reply['id']])),
        );
        self::assertSame(['post Jonas: Spam', 'thread Admin 2: '], array_map(static fn (array $row): string => "{$row['content_type']} {$row['username']}: {$row['reason']}", static::$db->select('SELECT content_type, username, reason FROM deletion_log ORDER BY content_type')));

        self::assertSame(['first steps'], static::$db->column('SELECT t.name FROM thread_tags tt INNER JOIN tags t ON t.id = tt.tag_id WHERE tt.thread_id = ?', [$this->mapped('thread', 1)]));
        $poll = $this->row('SELECT * FROM polls') ?? [];
        self::assertSame([$this->mapped('thread', 1), 'Which tent?', 2, 'after_vote', 1, 4_000_000_000], [(int) $poll['thread_id'], $poll['question'], (int) $poll['max_choices'], $poll['results'], (int) $poll['change_vote'], (int) $poll['close_at']]);
        self::assertSame(['Dome' => 1, 'Tunnel & tarp' => 2], array_map(intval(...), static::$db->pairs('SELECT label, vote_count FROM poll_options ORDER BY id')));
        self::assertSame(['camp'], static::$db->column('SELECT shortcode FROM custom_emoji'));
    }

    private function assertConversationsAndProfilePosts(string $output): void
    {
        self::assertSame(['Tents' => ["Mira: Do you have **one**? 🙂\n[attach={$this->mapped('attachment', 23)}]", "Jonas: [quote=\"Mira\"]\none\n[/quote]\n\nTwo"], 'Left alone' => ['Mira: Hello?']], $this->conversationTexts());
        $tents = $this->mapped('conversation', 1);
        self::assertSame([0, 1], array_map(intval(...), static::$db->column('SELECT is_open FROM conversations ORDER BY id')));
        self::assertSame([[1, 0], [0, 1]], array_map(fn (int $member): array => array_map(intval(...), array_values($this->row('SELECT is_unread, is_starred FROM conversation_participants WHERE conversation_id = ? AND user_id = ?', [$tents, $this->mapped('user', $member)]) ?? [])), [2, 3]));
        self::assertSame('left', $this->scalar('SELECT state FROM conversation_participants WHERE conversation_id = ? AND user_id = ?', [$this->mapped('conversation', 2), $this->mapped('user', 2)]));
        self::assertSame('notes.txt', $this->conversationFile($tents)['filename']);

        self::assertSame([[$this->mapped('user', 2), 'Jonas', 'Happy **birthday**!']], array_map(static fn (array $row): array => [(int) $row['profile_user_id'], (string) $row['username'], (string) $row['message']], static::$db->select('SELECT * FROM profile_posts')));
        self::assertMatchesRegularExpression('/Posts on profiles not everybody could see, left behind\s+1\b/', $output);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ?', [$tents]));
        self::assertMatchesRegularExpression('/Comments on profile posts, left behind\s+1\b/', $output);
        self::assertMatchesRegularExpression('/Reactions to other things than posts, left behind\s+1\b/', $output);
        self::assertMatchesRegularExpression('/Resources of the Resource Manager, left behind\s+1\b/', $output);
    }

    private function assertTeam(string $output): void
    {
        self::assertSame([[$this->mapped('user', 6), 'Spam & ads', 0]], array_map(static fn (array $row): array => [(int) $row['user_id'], (string) $row['reason'], (int) $row['expires_at']], static::$db->select('SELECT * FROM bans')));
        self::assertSame(
            [['reason' => 'Tone', 'by' => 'Admin 2', 'about' => 'Welcome & <hello>!', 'note' => "In XenForo it counted 2 points.\nSecond time", 'state' => 'until 4000000000'], ['reason' => 'Name', 'by' => 'Former member', 'note' => 'In XenForo it counted 1 point.', 'state' => 'expired']],
            $this->warningsOf(3),
        );
        self::assertSame(['post Jonas: Welcome & <hello>!' => ['Mira: Not <nice>', 'Whoever left: Agreed'], 'user Spammer: Spammer' => ['Mira: Spam']], $this->openReports());
        // As the post was when it was reported.
        self::assertSame(['{"message":"As it **was**"}'], static::$db->column('SELECT DISTINCT snapshot FROM report_comments WHERE snapshot IS NOT NULL'));
        self::assertMatchesRegularExpression('/Open reports of other things than posts and members, left out\s+1\b/', $output);
        self::assertSame([0 => 'New member', 25 => 'Member'], $this->titleLadder());
        self::assertSame([['Boss'], ['spam.example']], [$this->addedLines(Setting::ReservedUsernames), $this->addedLines(Setting::BlockedEmailDomains)]);
        self::assertSame([[$this->mapped('thread', 1), $this->mapped('user', 4), 'Off topic', 0]], array_map(static fn (array $row): array => [(int) $row['thread_id'], (int) $row['user_id'], (string) $row['reason'], (int) $row['expires_at']], static::$db->select('SELECT * FROM thread_reply_bans')));
    }

    /** @return array<string, list<string>> title => "author: message" */
    private function conversationTexts(): array
    {
        $texts = [];
        foreach (static::$db->select('SELECT c.title, m.username, m.message FROM conversations c INNER JOIN conversation_messages m ON m.conversation_id = c.id ORDER BY c.id, m.id') as $row) {
            $texts[(string) $row['title']][] = "{$row['username']}: {$row['message']}";
        }
        return $texts;
    }

    private function assertMembers(string $output): void
    {
        self::assertSame(['Admin 2', SystemGroup::Administrator->value], [$this->member(1)['username'], (int) $this->member(1)['primary_group_id']]);
        $mira = $this->member(2);
        self::assertSame(
            ['Night owl', 'https://mira.example/', 'Hamburg', '**Early** to bed 🙂', "Tents\nand stars", 'de', 'Europe/Berlin', 'followed'],
            [$mira['custom_title'], $mira['website'], $mira['location'], $mira['signature'], $mira['about'], $mira['locale'], $mira['timezone'], $mira['profile_posts_from']],
        );
        self::assertGreaterThan(0, (int) $mira['avatar_version']);
        self::assertSame(['email_pending', 'moderated', 'valid'], [$this->member(5)['state'], $this->member(7)['state'], $mira['state']]);
        self::assertSame([1, 0, 1], [(int) $mira['show_online'], (int) $this->member(4)['show_online'], (int) $mira['allow_conversations']]);
        self::assertSame(['nobody', 0], [$this->member(3)['profile_posts_from'], (int) $this->member(3)['allow_conversations']]);
        // Only birthdays members showed, and the year where they showed that as well.
        self::assertSame([[7, 11, 1990], [0, 0, 0], [3, 4, 0]], [$this->birthday(2), $this->birthday(3), $this->birthday(4)]);

        // Who had all powers has them here; who had some, or some in one forum, keeps the group alone.
        self::assertSame(
            [[SystemGroup::Moderator->value, ['Moderating']], [SystemGroup::Registered->value, ['Administrative']], [SystemGroup::Registered->value, ['Moderating']], [SystemGroup::Registered->value, ['Friends']]],
            array_map(fn (int $member): array => [(int) $this->member($member)['primary_group_id'], $this->ownGroups($member)], [3, 4, 7, 2]),
        );
        self::assertStringContainsString('and have none here: Lena, Waiting.', $output);
        self::assertSame('green', $this->scalar("SELECT style FROM user_groups WHERE title = 'Friends'"));

        self::assertSame(['Seen at: text, everyone', 'Tent: choice, everyone, required, in posts [Dome|Tunnel & tarp]', 'Notes: textarea, staff'], $this->profileFields());
        self::assertSame(['Seen at' => 'Lake, Forest', 'Tent' => 'Tunnel & tarp', 'Notes' => 'Pays late'], $this->answers(2));
        self::assertSame([], $this->answers(3));
        // A profile for members only, which guests would see here: but what stood beside posts, or is for the team, was no secret.
        self::assertSame(['Patience', '', '', '', [0, 0, 0]], [$this->member(7)['signature'], $this->member(7)['website'], $this->member(7)['location'], (string) $this->member(7)['about'], $this->birthday(7)]);
        self::assertSame(['Tent' => 'Dome', 'Notes' => 'Shy'], $this->answers(7));
        self::assertMatchesRegularExpression('/Profiles not everybody could see, left empty\s+1\b/', $output);
        // The administrator belongs to the team, which nobody ignores here.
        self::assertSame([[6], [3]], [$this->others('user_ignores', 2), $this->others('member_follows', 2)]);

        self::assertSame('', $this->member(6)['password_hash']);
        self::assertMatchesRegularExpression('/Members who must set a new password\s+3\b/', $output);
        foreach ([2 => ['Mira', 'Mira-pass-1234'], 3 => ['Jonas', 'Jonas-pass-123'], 4 => ['Lena', 'Lena-pass-1234']] as $member => [$name, $password]) {
            $client = $this->newClient();
            $client->post('/login', ['login' => $name, 'password' => 'Wrong-pass-1234']);
            self::assertStringNotContainsString('$argon2id$', (string) $this->member($member)['password_hash']);
            $client->post('/login', ['login' => $name, 'password' => $password]);
            self::assertStringStartsWith('$argon2id$', (string) $this->member($member)['password_hash'], $name);
        }
    }

    private function assertForums(string $output): void
    {
        $general = $this->row('SELECT * FROM nodes WHERE id = ?', [$this->mapped('forum', 2)]) ?? [];
        self::assertSame(['General & more', 'Talk about <anything>', $this->mapped('forum', 1), 'forum'], [$general['title'], $general['description'], (int) $general['parent_id'], $general['node_type']]);
        self::assertSame(['Main'], static::$db->column("SELECT title FROM nodes WHERE node_type = 'category' ORDER BY display_order"));
        self::assertSame(['link', 'https://shop.example/'], array_values($this->row('SELECT node_type, link_url FROM nodes WHERE id = ?', [$this->mapped('forum', 5)]) ?? []));
        self::assertSame([[true, 'last_post'], [true, 'created'], [false, 'last_post']], [$this->countsAndSorts(2), $this->countsAndSorts(6), $this->countsAndSorts(11)]);
        self::assertSame([0, 1], array_map(fn (int $forum): int => (int) $this->scalar('SELECT allow_posting FROM nodes WHERE id = ?', [$this->mapped('forum', $forum)]), [9, 2]));
        self::assertSame(1, (int) $this->scalar('SELECT require_prefix FROM nodes WHERE id = ?', [$this->mapped('forum', 6)]));
        self::assertStringContainsString('Neither forums, links nor pages, and left behind: Unanswered.', $output);
        self::assertStringContainsString('moderation permissions there: General & more (Waiting).', $output);
        self::assertSame(1, substr_count($output, 'Permissions single members had in single forums were not carried over; give them to a group these members are in: Jonas.'), $output);

        // The private staff room and what is below it: those it names alone, whatever others see elsewhere.
        self::assertSame(
            ['' => ['General & more: vro', 'Staff room: ', 'Below the staff room: ', 'Market: v', 'Applications: vro'], 'Mira' => ['General & more: vro', 'Staff room: ', 'Below the staff room: ', 'Market: vro', 'Applications: vr'],
                'Jonas' => ['General & more: vro', 'Staff room: vro', 'Below the staff room: vro', 'Market: vro', 'Applications: vr'], 'Waiting' => ['General & more: vro', 'Staff room: vro', 'Below the staff room: vro', 'Market: vro', 'Applications: vr'],
                'Lena' => ['General & more: vro', 'Staff room: ', 'Below the staff room: ', 'Market: vro', 'Applications: vr']],
            array_map(fn (string $name): array => array_map(fn (int $forum): string => $this->scalar('SELECT title FROM nodes WHERE id = ?', [$this->mapped('forum', $forum)]) . ': ' . $this->sees($name, $forum), [2, 3, 4, 6, 11]), ['' => '', 'Mira' => 'Mira', 'Jonas' => 'Jonas', 'Waiting' => 'Waiting', 'Lena' => 'Lena']),
        );
        // Only friends of the team sell; applications wait for approval.
        self::assertSame(['tr', 'tr', 't?r?', ''], [$this->writes('Mira', 2), $this->writes('Mira', 6), $this->writes('Mira', 11), $this->writes('Mira', 3)]);
        self::assertSame(['tr', 'r', 't?r?', ''], [$this->writes('Lena', 2), $this->writes('Lena', 6), $this->writes('Lena', 11), $this->writes('Lena', 3)]);
        $this->client->get('/forums/' . $this->mapped('forum', 3))->assertStatus(404);
        $this->page($this->client, '/forums/' . $this->mapped('forum', 2))->assertOk()->assertSee('Welcome &amp; &lt;hello&gt;!');
    }

    /** What a member, or a guest (""), may see of an old forum: "v" the forum, "r" its threads, "o" also those of others. */
    private function sees(string $username, int $oldForum): string
    {
        $permissions = $this->app()->container->get(PermissionService::class);
        $rights = $username === '' ? $permissions->forGuests() : $permissions->load((int) $this->scalar('SELECT permission_combination_id FROM users WHERE username = ?', [$username]));
        $forum = $this->mapped('forum', $oldForum);
        return ($rights->has(Permission::ViewNode, $forum) ? 'v' : '') . ($rights->has(Permission::ViewThreads, $forum) ? 'r' : '') . ($rights->has(Permission::ViewOthersThreads, $forum) ? 'o' : '');
    }

    /** @return list<string> the groups of a member that came along */
    private function ownGroups(int $oldId): array
    {
        return array_map(strval(...), static::$db->column('SELECT g.title FROM user_group_members m INNER JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.is_system = ? ORDER BY g.title', [$this->mapped('user', $oldId), false]));
    }
}
