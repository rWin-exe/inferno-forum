<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\Connection;
use Inferno\Settings\Setting;
use Inferno\Tests\Support\TestDatabase;
use Inferno\Tests\Support\WoltlabFixture;
use Inferno\User\SystemGroup;
use Override;

/** WoltLab Suite Forum, and Burning Board 2 to 4: tests named for a version import a forum of its. */
final class WoltlabImportTest extends ImportTestCase
{
    private const int NOW = WoltlabFixture::NOW;

    private WoltlabFixture $fixture;
    /** @var list<string>|null where the forum's database is, when not in the fixture's file */
    private ?array $source = null;

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = WoltlabFixture::create(match (true) {
            str_contains($this->name(), 'Version2') => 2,
            str_contains($this->name(), 'Version3') => 3,
            str_contains($this->name(), 'Version4') => 4,
            default => 6,
        });
        parent::setUp();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->fixture->remove();
        parent::tearDown();
    }

    /** WoltLab Suite Forum has all there is as it is. */
    #[Override]
    protected function fillFixture(): void
    {
    }

    #[Override]
    protected function source(): string
    {
        return 'woltlab';
    }

    #[Override]
    protected function sourceOptions(): array
    {
        return [...$this->source ?? parent::sourceOptions(), "--prefix={$this->fixture->prefix()}"];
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

    public function testImportsVersion2(): void
    {
        $output = $this->importsAll();
        self::assertStringContainsString('What was read is Burning Board 2.', $output);
        // Which of its rights make an administrator, nobody outside knows for sure.
        self::assertStringContainsString('have none here: Ada, Bram, Hugo.', $output);
        self::assertSame([0 => 'Cabin boy', 30 => 'Mate'], $this->titleLadder());
        self::assertSame('Cleo Я', $this->member(3)['username']);
        self::assertStringContainsString('until you allow others: Locked.', $output);
        self::assertStringContainsString('they cannot reply there: Applications (registered members).', $output);
        self::assertMatchesRegularExpression("/Polls with the number of votes behind each answer, as it kept nobody's vote\\s+1\\b/", $output);
        self::assertMatchesRegularExpression('/Events of the calendar, left behind\s+1\b/', $output);
    }

    public function testImportsVersion3(): void
    {
        $output = $this->importsAll();
        self::assertStringContainsString('What was read is Burning Board 3.1.8.', $output);
        foreach (['Friends of members', 'Answers of members to what others wrote on their profile', 'Stars threads were given', 'Private messages never sent'] as $what) {
            self::assertMatchesRegularExpression("/{$what}, left behind\\s+1\\b/", $output);
        }
    }

    public function testImportsVersion4(): void
    {
        $output = $this->importsAll();
        self::assertStringContainsString('What was read is Burning Board 4.1.24.', $output);
        self::assertMatchesRegularExpression('/Reactions "Dislike" the board does not have\s+1\b/', $output);
    }

    public function testImportsVersion6(): void
    {
        $output = $this->importsAll();
        self::assertStringContainsString('What was read is WoltLab Suite Forum 6.2.3.', $output);
        self::assertMatchesRegularExpression('/Reactions "Confused" the board does not have\s+1\b/', $output);
        self::assertMatchesRegularExpression('/Articles, left behind\s+2\b/', $output);
        self::assertMatchesRegularExpression('/Pages made of templates, left behind\s+1\b/', $output);
        self::assertSame([
            'legal-notice' => ['Legal notice', 'Harbour **Club**', true], 'tides' => ['Tide & tables', "## June\n\nHigh at 9", true],
            // Not everybody could read these.
            'crew' => ['For the crew', 'Rota', false], 'draft' => ['Draft', 'Soon', false],
        ], $this->ownPages());
        self::assertSame([['Length', '4 metres']], array_map(array_values(...), static::$db->select('SELECT f.title, v.value FROM thread_fields f INNER JOIN thread_field_values v ON v.field_id = f.id')));
        self::assertSame([$this->mapped('user', 3)], static::$db->ints('SELECT user_id FROM node_ignores WHERE node_id = ?', [$this->mapped('forum', 8)]));
        self::assertMatchesRegularExpression('/Threads members ignored, which they can only do with forums here\s+1\b/', $output);
    }

    /** WoltLab's forums run on MySQL and MariaDB alone. */
    public function testImportsVersion2FromMariadb(): void
    {
        $this->importsFromMariadb();
    }

    public function testImportsVersion3FromMariadb(): void
    {
        $this->importsFromMariadb();
    }

    public function testImportsVersion4FromMariadb(): void
    {
        $this->importsFromMariadb();
    }

    public function testImportsVersion6FromMariadb(): void
    {
        $this->importsFromMariadb();
    }

    private function importsFromMariadb(): void
    {
        if (TestDatabase::engine() !== 'mysql') {
            self::markTestSkipped('The import from MariaDB runs with INFERNO_TEST_DB=mysql.');
        }
        // The forum's tables beside the board's, written outside the test's transaction for the import to see them.
        $credentials = TestDatabase::credentials();
        $woltlab = Connection::fromConfig(['driver' => 'mysql', ...$credentials]);
        try {
            $this->fixture->write($woltlab);
            $this->source = ['--db=mysql', "--db-host={$credentials['host']}", "--db-port={$credentials['port']}", "--db-name={$credentials['database']}", "--db-user={$credentials['username']}", "--db-pass={$credentials['password']}"];
            $this->importsAll();
        } finally {
            $this->fixture->drop($woltlab);
        }
    }

    private function importsAll(): string
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringNotContainsString('stayed behind, since', $output);
        $this->assertMembers($output);
        $this->assertProfiles();
        $this->assertForums($output);
        $this->assertThreads();
        $this->assertPosts();
        $this->assertConversations();
        $this->assertTeam($output);

        // An import that goes on makes nothing twice.
        $before = $this->counts();
        [$code, $again] = $this->import();
        self::assertSame(0, $code, $again);
        self::assertSame($before, $this->counts());
        return $output;
    }

    private function assertMembers(string $output): void
    {
        $version = $this->fixture->version;
        $member = $this->member(3);
        self::assertSame(['member3@old.example', 'Sailor & cook', 'See **you** :anchor:', 'Pier & 7', $version === 2 ? 'http://cleo.example' : 'https://cleo.example', $version === 2 ? '' : 'I sail & cook.', 'America/New_York'], [
            $member['email'], $member['custom_title'], $member['signature'], $member['location'], $member['website'], (string) $member['about'], $member['timezone'],
        ]);
        self::assertSame([[14, 7, 1990], $version === 2 ? [0, 0, 0] : [3, 2, 0]], [$this->birthday(3), $this->birthday(4)]);
        self::assertSame([$version === 2 ? 'en' : 'de', 0, $version === 2 ? 1 : 0, $version > 3 ? 'followed' : 'members'], [$this->member(4)['locale'], (int) $this->member(4)['show_online'], (int) $this->member(4)['allow_conversations'], $this->member(4)['profile_posts_from']]);
        self::assertSame(['email_pending', 'valid'], [$this->member(6)['state'], $this->member(5)['state']]);
        // The team had taken Hugo's away in version 3; Dara's lies where it did before version 6.2.
        self::assertSame([true, $version > 3, false], array_map(fn (int $id): bool => (int) $this->member($id)['avatar_version'] > 0, [3, 4, 8]));
        $knowsTeam = $version > 2;
        self::assertSame(
            [($knowsTeam ? SystemGroup::Administrator : SystemGroup::Registered)->value, ($knowsTeam ? SystemGroup::Moderator : SystemGroup::Registered)->value, SystemGroup::Registered->value, SystemGroup::Registered->value],
            array_map(fn (int $id): int => (int) $this->member($id)['primary_group_id'], [1, 2, 3, 8]),
        );
        self::assertStringContainsString($knowsTeam ? 'have none here: Hugo.' : 'Hugo.', $output);
        self::assertSame([$version === 2 ? ['Crew', 'Sailors'] : ['Crew', 'Old hands', 'Sailors'], ['Newcomers'], []], array_map($this->groupsOf(...), [3, 7, 9]));
        self::assertSame(['admin', 'Everybody with a boat'], array_values($this->row('SELECT style, description FROM user_groups WHERE id = ?', [$this->mapped('group', 6)]) ?? []));
        self::assertSame([['open', [], [], []], ['request', [3], [], []]], [$this->groupRoles(6), $this->groupRoles(7)]);
        self::assertSame($version === 2 ? 0 : $this->mapped('group', 8), $version === 2 ? 0 : (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Old hands' AND access = 'invite'"));
        self::assertSame([$version === 2 ? [] : [8], $version > 3 ? [4] : [], $version > 3 ? ['Cleopatra > Cleo'] : []], [$this->others('user_ignores', 4), $this->others('member_follows', 3), $this->formerNames()]);
        self::assertSame($version > 3 ? [[3, 'GitHub', '4711', self::NOW - 100_000 + 3, 0]] : [], $this->signInAccounts());
        foreach ([3, 4] as $id) {
            $this->newClient()->login((string) $this->member($id)['username'], WoltlabFixture::PASSWORD);
        }
        self::assertMatchesRegularExpression('/Members who must set a new password\s+7\b/', $output);
    }

    private function assertProfiles(): void
    {
        $version = $this->fixture->version;
        [$boat, $gender] = ['Boat & oar: choice, everyone, required [Sail & oar|Motor]', ['Gender: choice, everyone [Male|Female]', 'Occupation: text, everyone']];
        self::assertSame(match ($version) {
            2 => ['Occupation: text, everyone', $boat, 'Knots: text, staff'],
            default => [
                ...[4 => ['Shop: text, everyone'], 6 => ['Shop: url, everyone']][$version] ?? [], ...$gender, $boat, 'Home port: text, ' . ($version === 3 ? 'everyone' : 'members'),
                'Knots: text, everyone', 'Motto: textarea, everyone', 'Licence: choice, staff [Yes|No]',
            ],
        }, $this->profileFields());
        self::assertSame(match ($version) {
            2 => ['Occupation' => 'Cook', 'Boat & oar' => 'Sail & oar', 'Knots' => 'Bowline'],
            default => [
                ...[4 => ['Shop' => 'cleo'], 6 => ['Shop' => 'https://shop.example/cleo']][$version] ?? [], 'Gender' => 'Female', 'Occupation' => 'Cook', 'Boat & oar' => 'Sail & oar', 'Home port' => 'Kiel',
                'Knots' => 'Bowline, Reef knot', 'Motto' => 'Slow and steady', 'Licence' => 'Yes',
            ],
        }, $this->answers(3));
        // What somebody showed only to those they follow stays there.
        self::assertSame(['', []], [(string) $this->member(5)['about'], $this->answers(5)]);
        self::assertSame($version === 2 ? [] : [['Dara', $version === 4 ? 'Nice \[i\]boat\[/i\] 🙂' : 'Nice *boat* 🙂']], array_map(array_values(...), static::$db->select('SELECT username, message FROM profile_posts')));
    }

    private function assertForums(string $output): void
    {
        $version = $this->fixture->version;
        $forum = $this->row('SELECT * FROM nodes WHERE id = ?', [$this->mapped('forum', 2)]) ?? [];
        self::assertSame(['Boats & more', 'Buy, sell & swap', $this->mapped('forum', 1), 'forum', $version > 3 ? 1 : 0], [$forum['title'], $forum['description'], (int) $forum['parent_id'], $forum['node_type'], (int) $forum['require_prefix']]);
        self::assertSame(['category', 'link'], array_map(fn (int $id): mixed => $this->scalar('SELECT node_type FROM nodes WHERE id = ?', [$this->mapped('forum', $id)]), [1, 5]));
        self::assertSame(['https://shop.example/', 0, $version === 6 ? 'questions' : 'discussions'], [
            $this->scalar('SELECT link_url FROM nodes WHERE id = ?', [$this->mapped('forum', 5)]), (int) $this->scalar('SELECT allow_posting FROM nodes WHERE id = ?', [$this->mapped('forum', 8)]),
            $this->scalar('SELECT forum_mode FROM nodes WHERE id = ?', [$this->mapped('forum', 9)]),
        ]);
        self::assertSame([[true, 'last_post'], [false, $version === 2 ? 'last_post' : 'title']], [$this->countsAndSorts(2), $this->countsAndSorts(8)]);
        // Boats; the crew's, and one in it; news, where answers wait; applications; left out of the list; one where threads wait.
        $rights = fn (string $name): array => array_map(fn (int $forum): string => $this->reads($name, $forum) . ':' . $this->writes($name, $forum), [2, 3, 11, 4, 6, 7, 10]);
        // Version 2 has one right for what need not wait, and could not hide the threads of others.
        [$news, $own, $workshop] = $version === 2 ? ['all:r?', 'all:t', 'all:t?r?'] : ['all:r?', 'own:tr', 'all:t?r'];
        self::assertSame(['all:tr', ':', ':', $news, $own, ':', $workshop], $rights('Dara'));
        self::assertSame(['all:tr', 'all:tr', 'all:tr', $news, $own, ':', $workshop], $rights((string) $this->member(3)['username']));
        self::assertSame(['all:tr', 'all:tr', 'all:tr', 'all:tr', 'all:tr', ':', $version === 2 ? 'all:t?r?' : 'all:tr'], $rights('Bram'));
        // One of Gwen's groups took from her what others gave her.
        self::assertSame(['all:r', ':', ':', $news, $own, ':', $version === 2 ? 'all:r?' : 'all:r'], $rights('Gwen'));
        if ($version > 2) {
            self::assertSame(array_fill(0, 7, 'all:tr'), $rights('Ada'));
        }
        self::assertStringContainsString('Newcomers (Boats & more, Workshop).', $output);
        self::assertStringContainsString('until you allow others: Attic.', $output);
        self::assertStringContainsString("moderation permissions there: " . match ($version) {
            2 => 'Boats & more (Cleo Я)',
            3 => 'Boats & more (Cleo); News (Old hands)',
            default => 'News (Old hands); Boats & more (Cleo)',
        } . '.', $output);
        self::assertStringContainsString("look at them there: Crew's cabin (Dara).", $output);
        $guest = $this->newClient();
        $guest->get("/forums/{$this->mapped('forum', 2)}/boats-more")->assertOk();
        $guest->get("/forums/{$this->mapped('forum', 3)}/crew-s-cabin")->assertStatus(404);
        self::assertSame([[[3, 2, $version > 3 ? 0 : 1]], $version === 6 ? [[3, 9, 0, 'thread'], [4, 2, 0, 'message']] : [[4, 2, 0, 'thread']]], [$this->watches('thread'), $this->watches('node')]);
    }

    private function assertThreads(): void
    {
        $version = $this->fixture->version;
        $numbers = static fn (array $row): array => array_values(array_map(static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value, $row));
        self::assertSame(['A dinghy with oars', $this->mapped('user', 3), 120, 1, 0, 'visible'], $numbers($this->threadRow(1, 'title, user_id, view_count, is_sticky, is_locked, state')));
        self::assertSame([[0, 'Passer-by', 'moderated'], [1, 'visible']], [$numbers($this->threadRow(6, 'user_id, username, state')), $numbers($this->threadRow(2, 'is_locked, state'))]);
        // Where it was moved from, a thread only leads to where it is.
        self::assertSame($this->mapped('thread', 1), $this->mapped('thread', 7));
        $prefix = fn (int $thread): array => array_values($this->row('SELECT p.title, p.style FROM threads t INNER JOIN thread_prefixes p ON p.id = t.prefix_id WHERE t.id = ?', [$this->mapped('thread', $thread)]) ?? []);
        self::assertSame(match ($version) {
            2 => [['For sale', 'neutral'], [], ['Swap', 'neutral'], ['Old', 'neutral']],
            3 => [['For sale', 'neutral'], ['Solved', 'green'], ['Swap', 'neutral'], ['Old', 'neutral']],
            default => [['For sale', 'green'], ['Sorted', 'green'], [], []],
        }, array_map($prefix, [1, 2, 9, 10]));
        self::assertSame($version > 3 ? ['Boats & more', 'Boats & more', 'Boats & more', 'Workshop', 'Boats & more'] : ['Boats & more', 'Boats & more', 'Questions', 'Questions', 'Logbook', ...$version === 3 ? ['Boats & more'] : []], static::$db->column(
            'SELECT n.title FROM node_prefixes x INNER JOIN thread_prefixes p ON p.id = x.prefix_id INNER JOIN nodes n ON n.id = x.node_id ORDER BY p.display_order, n.id',
        ));
        self::assertSame(match ($version) {
            2 => [],
            3 => ['boats', 'wood'],
            // A thread could have several labels, but has one prefix here.
            default => ['Urgent', 'boats', 'wood'],
        }, static::$db->column('SELECT g.name FROM thread_tags t INNER JOIN tags g ON g.id = t.tag_id WHERE t.thread_id = ? ORDER BY CASE WHEN g.name = ? THEN 0 ELSE 1 END, g.name', [$this->mapped('thread', 1), 'Urgent']));
        self::assertSame([[$this->mapped('thread', 3), $this->mapped('forum', 2), 0]], array_map($numbers, static::$db->select('SELECT thread_id, node_id, ends_at FROM thread_announcements')));
        self::assertSame([1], $numbers($this->threadRow(3, 'is_sticky')));
        self::assertSame($version === 6 ? ['question', $this->mapped('post', 14)] : ['discussion', 0], $numbers($this->threadRow(9, 'thread_type, solution_post_id')));
        self::assertSame($version === 2 ? [] : [['post', 'Bram', self::NOW - 950, 'Off topic'], ['thread', 'Ada', self::NOW - 590, 'Spam & co']], array_map(
            $numbers,
            static::$db->select('SELECT d.content_type, u.username, d.deleted_at, d.reason FROM deletion_log d INNER JOIN users u ON u.id = d.user_id ORDER BY d.deleted_at'),
        ));
        self::assertSame($version > 3 ? [['To come', 'Regatta in *June*', self::NOW + 86_400 * 1200]] : [], array_map($numbers, static::$db->select('SELECT title, message, publish_at FROM scheduled_threads')));

        self::assertSame(match ($version) {
            2 => [['Buy & keep it?', 2, 0, 'always', 1_800_000_000]],
            default => [['Buy & keep it?', 2, 1, $version === 3 ? 'always' : 'after_vote', self::NOW + 86_400 * 1200], ['Pier or buoy?', 1, 0, 'always', 0]],
        }, array_map($numbers, static::$db->select('SELECT question, max_choices, change_vote, results, close_at FROM polls ORDER BY thread_id')));
        self::assertSame($version === 2 ? ['Yes (2)' => 0, 'No (0)' => 0, 'Maybe (1)' => 0] : ['Yes' => 2, 'No' => 0, 'Maybe' => 1], array_map(intval(...), static::$db->pairs('SELECT label, vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$this->mapped('thread', 1)])));
    }

    private function assertPosts(): void
    {
        $version = $this->fixture->version;
        $file = $this->mapped('attachment', 1);
        $first = $this->post(1);
        self::assertSame(["A **dinghy** with *oars* 🙂 :anchor:\n\n- oars\n- bucket\n\n[attach={$file}]", '192.0.2.7', 2], [$first['message'], $first['ip'], (int) $first['attach_count']]);
        self::assertSame(['dinghy.png', $first['id'], 7], array_values($this->row('SELECT filename, content_id, view_count FROM attachments WHERE id = ?', [$file]) ?? []));
        self::assertSame(['oars.txt', $first['id'], 10], array_values($this->row('SELECT filename, content_id, file_size FROM attachments WHERE id = ?', [$this->mapped('attachment', 2)]) ?? []));
        $second = $this->post(2);
        self::assertSame(match ($version) {
            2 => "**Its \\*length\\***\n\n[quote=\"Cleo\"]\nA dinghy\n[/quote]\n\nHow long is it?",
            default => "**Its \\*length\\***\n\n[quote=\"Cleo\" post={$first['id']}]\nA dinghy\n[/quote]\n\nHow long is it" . ($version === 6 ? ', @Cleo?' : '?'),
        }, $second['message']);
        self::assertSame([2, self::NOW - 940, $this->mapped('user', 2)], [(int) $second['edit_count'], (int) $second['last_edit_at'], (int) $second['last_edit_user_id']]);
        // "RE: …" says nothing, nor does the title of the thread.
        self::assertSame(['At the buoy', 'Tie up everything'], [$this->post(6)['message'], $this->post(7)['message']]);
        self::assertSame(['moderated', $version === 2 ? null : 'deleted'], [$this->post(4)['state'], $version === 2 ? null : $this->post(3)['state']]);
        self::assertSame($version > 3 ? [['Dara', 'How *long*?', self::NOW - 980]] : [], array_map(static fn (array $row): array => [$row['username'], $row['message'], (int) $row['created_at']], static::$db->select('SELECT username, message, created_at FROM post_revisions')));
        self::assertSame([4 => ['👍' => 1], 6 => ['👍' => 1, '😂' => 1]][$version] ?? [], $this->reactionsTo(1));
    }

    private function assertConversations(): void
    {
        $version = $this->fixture->version;
        $of = static fn (int $conversation): array => [
            static::$db->column('SELECT u.username FROM conversation_participants p INNER JOIN users u ON u.id = p.user_id WHERE p.conversation_id = ? AND p.state = ? ORDER BY u.id', [$conversation, 'active']),
            static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY id', [$conversation]),
            (int) static::$db->scalar('SELECT is_open FROM conversations WHERE id = ?', [$conversation]),
        ];
        $file = $this->mapped('attachment', 3);
        $pier = $this->mapped('conversation', 1);
        $cleo = (string) $this->member(3)['username'];
        self::assertSame([$version === 4 ? ['Bram', $cleo, 'Dara'] : [$cleo, 'Dara'], ['Tomorrow at **nine**?', "Yes [attach={$file}]", 'Good'], 1], $of($pier));
        self::assertSame('tides.txt', $this->conversationFile($pier)['filename']);
        self::assertSame(['Dara'], static::$db->column("SELECT u.username FROM conversation_participants p INNER JOIN users u ON u.id = p.user_id INNER JOIN conversation_folders f ON f.id = p.folder_id WHERE p.conversation_id = ? AND f.title = 'Plans'", [$pier]));
        self::assertSame([$this->mapped('user', 4)], static::$db->ints('SELECT user_id FROM conversation_participants WHERE conversation_id = ? AND is_unread = ?', [$pier, true]));
        $all = array_map(static fn (int $id): array => $of($id), static::$db->ints('SELECT id FROM conversations WHERE id <> ? ORDER BY id', [$pier]));
        self::assertSame(match ($version) {
            // Dara had deleted hers, and Hugo got his without the others knowing.
            2, 3 => [[[$cleo], ['At ten'], 1], [['Hugo'], ['At ten'], 0], [['Ada', 'Bram'], ['Under the mat'], 1]],
            // Nobody saw Hugo take part, and in version 6 Bram came when only the last was still to be written.
            default => [
                [['Hugo'], ['Tomorrow at **nine**?', 'Yes', 'Good'], 0], ...$version === 6 ? [[['Bram'], ['Good'], 0]] : [], [['Ada'], ['Under the mat'], 0], [['Dara'], ['So long'], 1],
            ],
        }, $all);
    }

    private function assertTeam(string $output): void
    {
        $version = $this->fixture->version;
        self::assertSame([['Emil', $version === 2 ? '' : 'Shouting & worse', $version > 3 ? self::NOW + 86_400 * 1200 : 0]], array_map(
            static fn (array $row): array => [(string) $row['username'], (string) $row['reason'], (int) $row['expires_at']],
            static::$db->select('SELECT u.username, b.reason, b.expires_at FROM bans b INNER JOIN users u ON u.id = b.user_id'),
        ));
        self::assertSame($version > 3 ? [
            ['reason' => 'Shouting', 'by' => 'Bram', 'message' => 'In every thread', 'note' => 'In WoltLab it counted 3 points.', 'state' => 'until ' . (self::NOW + 86_400 * 1200)],
            ['reason' => 'Swearing', 'by' => 'Bram', 'note' => 'In WoltLab it counted 1 point.', 'state' => 'withdrawn by Former member'],
        ] : [], $this->warningsOf(5));
        self::assertSame($version === 2 ? [] : ['WoltLab: Pays late'], $this->notesOf(5));
        self::assertSame($version > 3 ? ['post Dara: A dinghy with oars' => ['Cleo: Too *long*', 'Ada:'], 'user Emil: Emil' => ['Cleo: Shouts']] : [], $this->openReports());
        self::assertSame([['boss', 'skipper'], ['spam.example']], [$this->addedLines(Setting::ReservedUsernames), $this->addedLines(Setting::BlockedEmailDomains)]);
        self::assertStringContainsString('1 banned e-mail address was left out', $output);
    }

    public function testProfilesOnlyMembersSawAreFieldsForMembers(): void
    {
        $db = $this->fixture->connection();
        $option = (int) $db->scalar("SELECT optionID FROM wcf1_user_group_option WHERE optionName = 'user.profile.canViewUserProfile'");
        $db->execute('UPDATE wcf1_user_group_option_value SET groupID = 3 WHERE groupID = 1 AND optionID = ?', [$option]);
        [, $output] = $this->import();
        $member = $this->member(3);
        self::assertSame(['', '', '', 0], [$member['website'], $member['location'], (string) $member['about'], (int) $member['birth_day']]);
        self::assertSame(['aboutMe: textarea, members', 'homepage: url, members', 'location: text, members'], array_values(array_intersect(
            array_map(lcfirst(...), $this->profileFields()),
            ['aboutMe: textarea, members', 'homepage: url, members', 'location: text, members'],
        )));
        self::assertSame(['I sail & cook.', 'https://cleo.example/', 'Pier & 7'], array_values(array_intersect_key($this->answers(3), ['AboutMe' => 0, 'Homepage' => 0, 'Location' => 0])));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM profile_posts'));
        self::assertMatchesRegularExpression('/Comments on profiles not everybody could see, left behind\s+2\b/', $output);
    }

    /** Burning Board 2 kept somewhere what groups may in general, in a way known from memory alone. */
    public function testForumsOfVersion2StayClosedWithoutWhatGroupsMay(): void
    {
        $this->fixture->connection()->execute('ALTER TABLE bb1_groupvalues RENAME COLUMN value TO allowed');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('What groups could do in general was not found, only what single forums say.', $output);
        self::assertSame(['', '', ''], array_map(fn (int $forum): string => $this->reads((string) $this->member(3)['username'], $forum), [2, 4, 9]));
        // Nobody knows who saw profiles, either: guests did not, to be safe.
        self::assertSame(['Location: text, members', 'Homepage: url, members'], [$this->profileFields()[0], $this->profileFields()[4]]);
        self::assertSame('http://cleo.example/', $this->answers(3)['Homepage']);
    }

    /** A forum that wrote Russian into a database that thought it was Western European. */
    public function testReadsTextsTheDatabaseTookForOthersInVersion2(): void
    {
        $db = $this->fixture->connection();
        $db->update('bb1_languages', ['item' => 'windows-1251'], ['itemid' => 1]);
        $wrong = static fn (string $text): string => mb_convert_encoding(mb_convert_encoding($text, 'Windows-1251', 'UTF-8'), 'UTF-8', 'Windows-1252');
        $db->update('bb1_users', ['username' => $wrong('Мира')], ['userid' => 4]);
        $db->update('bb1_threads', ['topic' => $wrong('Добро пожаловать')], ['threadid' => 2]);
        $db->update('bb1_posts', ['message' => $wrong('Привет, [b]друзья[/b]')], ['postid' => 5]);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(['Мира', 'Добро пожаловать', 'Привет, **друзья**'], [$this->member(4)['username'], $this->threadRow(2, 'title')['title'], $this->post(5)['message']]);
        self::assertStringContainsString('though the forum wrote "windows-1251"', $output);
    }

    /** Tables of version 3 stay where they are when a forum moves on to a newer one in the same database. */
    public function testReadsTheNewestThereIsUnlessTold(): void
    {
        $older = WoltlabFixture::create(3);
        $db = $this->fixture->connection();
        foreach (['wbb1_1_board'] as $table) {
            $db->execute("CREATE TABLE {$table} (boardID INTEGER PRIMARY KEY)");
        }
        $older->remove();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('What was read is WoltLab Suite Forum 6.2.3.', $output);

        [$code, $output] = $this->import(['--prefix=wbb1_1_']);
        self::assertSame(1, $code);
        self::assertStringContainsString('These tables are missing: wcf1_group,', $output);
    }

    public function testRefusesWhatItDoesNotKnow(): void
    {
        [$code, $output] = $this->import(['--prefix=forum_']);
        self::assertSame(1, $code);
        self::assertStringContainsString('With the prefix "forum_" there are no tables of Burning Board 2 ("forum_boards"). Newer versions have one like "wcf1_".', $output);
        [$code, $output] = $this->import(['--prefix=wcf2_']);
        self::assertSame(1, $code);
        self::assertStringContainsString('There is no forum of WoltLab\'s with the prefix "wcf2_": neither "wbb2_board" (WoltLab Suite and Burning Board 4) nor "wbb2_1_board" (Burning Board 3).', $output);
    }

    /** What this import knows of the forum's own tables, it knows from other tools: a column may be called otherwise. */
    public function testGoesOnWithoutWhatItCannotRead(): void
    {
        $this->fixture->connection()->execute('ALTER TABLE wbb1_thread_user_status RENAME COLUMN threadID TO thread');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Watched threads and forums: this stayed behind, since the old forum keeps it in another way than the import knows.', $output);

        $this->fixture->connection()->execute('ALTER TABLE wbb1_thread_user_status RENAME COLUMN thread TO threadID');
        self::assertSame(0, $this->import()[0]);
        self::assertSame([[3, 2, 0]], $this->watches('thread'));
    }

    public function testOldAddressesLeadOn(): void
    {
        $this->import();
        $this->assertAddresses([
            '/thread/2-where-to-moor/' => 'thread', '/thread/2/' => 'thread', '/forum/thread/2-where-to-moor/?pageNo=2' => 'thread', '/thread/7-a-dinghy-with-oars/' => 'moved', '/forum/index.php?thread/2-where-to-moor/' => 'thread', '/index.php?thread/2-where-to-moor/&pageNo=3' => 'thread',
            '/thread/2-where-to-moor/?postID=6#post6' => 'post', '/forum/thread/?postID=6' => 'post', '/index.php?thread/2-where-to-moor/&postID=6#post6' => 'post', '/index.php?thread/&postID=6' => 'post',
            '/board/2-boats-more/' => 'forum', '/forum/board/2-boats-more/?pageNo=3' => 'forum', '/index.php?board/2-boats-more/' => 'forum',
            '/user/3-cleo/' => 'member', '/forum/user/3-cleo/#wall' => 'member', '/index.php?user/3-cleo/' => 'member', '/attachment/1-dinghy-png/' => 'file', '/forum/index.php?attachment/1-dinghy-png/' => 'file', '/tagged/1-boats/' => 'tag', '/index.php?tagged/1-boats/&objectType=com.woltlab.wbb.thread' => 'tag',
            // As version 4 wrote them.
            '/index.php/Thread/2-Where-to-moor/' => 'thread', '/forum/index.php/Thread/2-Where-to-moor/?postID=6#post6' => 'post', '/index.php/Board/2-Boats/' => 'forum', '/index.php/User/3-Cleo/' => 'member', '/index.php/Attachment/1/' => 'file', '/index.php/Tagged/1-boats/' => 'tag',
        ]);
    }

    public function testOldAddressesOfVersion3LeadOn(): void
    {
        $this->import();
        $this->assertAddresses([
            '/index.php?page=Thread&threadID=2' => 'thread', '/forum/index.php?page=Thread&threadID=2&pageNo=2' => 'thread', '/index.php?page=Thread&postID=6#post6' => 'post', '/index.php?page=Board&boardID=2' => 'forum', '/index.php?page=User&userID=3' => 'member',
            '/index.php?page=Attachment&attachmentID=1' => 'file', '/index.php?page=TaggedObjects&tagID=1' => 'tag',
            '/board2-boats/' => 'forum', '/forum/board2-boats/2-where-to-moor/' => 'thread', '/board2-boats/2-where-to-moor/index2.html' => 'thread', '/board2-boats/p6-re-where-to-moor/' => 'post', '/user/3-cleo/' => 'member', '/tag/1-boats/' => 'tag',
        ]);
    }

    public function testOldAddressesOfVersion2LeadOn(): void
    {
        $this->import();
        $this->assertAddresses([
            '/thread.php?threadid=2' => 'thread', '/forum/thread.php?threadid=2&page=2' => 'thread', '/thread.php?postid=6#post6' => 'post', '/board.php?boardid=2' => 'forum', '/profile.php?userid=3' => 'member', '/attachment.php?attachmentid=1' => 'file',
            '/archive/2/thread.html' => 'thread', '/forum/archive/2/3/thread.html' => 'thread', '/archive/2/board.html' => 'forum',
        ]);
    }

    /**
     * @param array<string, 'thread'|'moved'|'post'|'forum'|'member'|'file'|'tag'> $addresses old address => what it is of
     */
    private function assertAddresses(array $addresses): void
    {
        $new = [
            'thread' => '/threads/' . $this->mapped('thread', 2), 'moved' => '/threads/' . $this->mapped('thread', 1), 'post' => '/posts/' . $this->mapped('post', 6), 'forum' => '/forums/' . $this->mapped('forum', 2),
            'member' => '/members/' . $this->mapped('user', 3), 'file' => '/attachments/' . $this->mapped('attachment', 1), 'tag' => '/tags/' . $this->mapped('tag', 1),
        ];
        foreach ($addresses as $old => $of) {
            $location = $this->client->get($old)->assertStatus(301)->location();
            // Some with a slash at their end lead to the one without first.
            $location = str_contains($location, $new[$of]) ? $location : $this->client->get((string) preg_replace('~^https?://[^/]+~', '', $location))->assertStatus(301)->location();
            self::assertMatchesRegularExpression('~' . preg_quote($new[$of], '~') . '(?:[/?#]|$)~', $location, $old);
        }
        // What is hidden here is not confirmed.
        foreach (['/thread/4-cabin-talk/', '/thread/6-is-anybody-there/', '/thread/999-nothing/', '/thread/', '/index.php?thread/4-cabin-talk/', '/thread.php?threadid=4', '/index.php?page=Thread&threadID=4', '/board/3-crew-s-cabin/', '/board3-crew/', '/board3-crew/4-cabin-talk/', '/user/999-nobody/', '/board/seven/'] as $hidden) {
            self::assertSame(404, $this->page($this->client, $hidden)->status(), $hidden);
        }
    }

    /** @return list<string> the groups of the forum's own a member is in */
    private function groupsOf(int $oldId): array
    {
        return array_map(strval(...), static::$db->column('SELECT g.title FROM user_group_members m INNER JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.is_system = ? ORDER BY g.title', [$this->mapped('user', $oldId), false]));
    }
}
