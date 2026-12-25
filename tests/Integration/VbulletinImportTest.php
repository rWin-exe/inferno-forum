<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\Connection;
use Inferno\Settings\Setting;
use Inferno\Tests\Support\TestDatabase;
use Inferno\Tests\Support\VbulletinFixture;
use Inferno\User\SystemGroup;
use Override;

/** vBulletin 4, and 3 and 5: tests named for a version import a forum of its. */
final class VbulletinImportTest extends ImportTestCase
{
    private const int NOW = VbulletinFixture::NOW;

    private VbulletinFixture $fixture;
    /** @var list<string>|null where the forum's database is, when not in the fixture's file */
    private ?array $source = null;

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = VbulletinFixture::create(match (true) {
            str_contains($this->name(), 'Version3') => 3,
            str_contains($this->name(), 'Version5') => 5,
            default => 4,
        });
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
        // Version 4 has all but what only version 5 brought: members who follow each other, and threads that appear later.
        $this->fixture->connection()->insert('vb_userlist', ['userid' => 3, 'relationid' => 2, 'type' => 'follow', 'friend' => 'yes'], idColumn: null);
    }

    #[Override]
    protected function source(): string
    {
        return 'vbulletin';
    }

    #[Override]
    protected function sourceOptions(): array
    {
        return [...$this->source ?? parent::sourceOptions(), '--prefix=vb_'];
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

    public function testImportsVersion3(): void
    {
        $this->importsAll();
    }

    public function testImportsVersion4(): void
    {
        $this->importsAll();
    }

    public function testImportsVersion5(): void
    {
        $output = $this->importsAll();
        self::assertSame([[2], []], [$this->others('member_follows', 3), $this->others('member_follows', 5)]);
        self::assertSame(
            ['To come', 'Soon more', self::NOW + 86_400 * 1200],
            array_values(array_map(static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value, $this->row('SELECT title, message, publish_at FROM scheduled_threads') ?? [])),
        );
        self::assertMatchesRegularExpression('/Threads in blogs, articles and groups, and messages on profiles, left behind\s+1\b/', $output);
        self::assertMatchesRegularExpression('/Reports to the team, left behind\s+1\b/', $output);
        self::assertSame("That helped\n\nhttps://pegs.example/", $this->post($this->fixture->post(10))['message']);
        // It keeps no roles in single channels.
        self::assertSame(0, $this->mapped('group', 9));
    }

    /** Version 3.6 had no visitor messages, tags, prefixes, contacts, hidden profiles nor earlier versions of posts. */
    public function testImportsVersion3WithoutWhatCameLater(): void
    {
        $db = $this->fixture->connection();
        $db->update('vb_setting', ['value' => '3.6.12'], ['varname' => 'templateversion']);
        foreach (['visitormessage', 'userlist', 'profileblockprivacy', 'prefix', 'forumprefixset', 'tag', 'tagthread', 'postedithistory', 'socialgroup', 'post_thanks'] as $table) {
            $db->execute("DROP TABLE vb_{$table}");
        }
        $db->execute('ALTER TABLE vb_thread DROP COLUMN prefixid');
        $db->execute('ALTER TABLE vb_user DROP COLUMN fbuserid');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringNotContainsString('stayed behind, since', $output);
        self::assertSame([[4], []], [$this->others('user_ignores', 2), $this->others('user_ignores', 3)]);
        self::assertSame(['members', 'members'], [$this->member(2)['profile_posts_from'], $this->member(3)['profile_posts_from']]);
        self::assertSame(['Home', 'How do I pitch it?'], [$this->member(5)['location'], $this->threadRow(6, 'title')['title']]);
    }

    private function importsAll(): string
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringNotContainsString('stayed behind, since', $output);
        $this->assertMembers($output);
        $this->assertForums($output);
        $this->assertThreadsAndPosts();
        $this->assertConversations();
        if ($this->fixture->version < 5) {
            $this->assertVisitorMessagesAndAnnouncements($output);
        }
        $this->assertTeam($output);

        // An import that goes on makes nothing twice.
        $before = $this->counts();
        [$code, $again] = $this->import();
        self::assertSame(0, $code, $again);
        self::assertSame($before, $this->counts());
        return $output;
    }

    /** vBulletin runs on MySQL and MariaDB alone. */
    public function testImportsVersion3FromMariadb(): void
    {
        $this->importsFromMariadb();
    }

    public function testImportsVersion4FromMariadb(): void
    {
        $this->importsFromMariadb();
    }

    public function testImportsVersion5FromMariadb(): void
    {
        $this->importsFromMariadb();
    }

    private function importsFromMariadb(): void
    {
        if (TestDatabase::engine() !== 'mysql') {
            self::markTestSkipped('The import from MariaDB runs with INFERNO_TEST_DB=mysql.');
        }
        // vBulletin's tables beside the board's, written outside the test's transaction for the import to see them.
        $credentials = TestDatabase::credentials();
        $vbulletin = Connection::fromConfig(['driver' => 'mysql', ...$credentials]);
        try {
            $this->fixture->write($vbulletin);
            $this->source = ['--db=mysql', "--db-host={$credentials['host']}", "--db-port={$credentials['port']}", "--db-name={$credentials['database']}", "--db-user={$credentials['username']}", "--db-pass={$credentials['password']}"];
            $this->importsAll();
        } finally {
            $this->fixture->drop($vbulletin);
        }
    }

    public function testProfilesOnlyMembersSawAreFieldsForMembers(): void
    {
        $this->fixture->connection()->update('vb_usergroup', ['genericpermissions' => 0], ['usergroupid' => 1]);
        [, $output] = $this->import();
        $member = $this->member(2);
        self::assertSame(['', '', '', 0], [$member['website'], $member['location'], (string) $member['about'], (int) $member['birth_day']]);
        self::assertSame(['Biography: text, members', 'Location: text, members'], array_slice($this->profileFields(), 0, 2));
        self::assertSame(['I camp & cook.', 'Lake & hills'], array_slice(array_values($this->answers(2)), 0, 2));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM profile_posts'));
        self::assertMatchesRegularExpression('/Messages on profiles not everybody could see, left behind\s+2\b/', $output);
    }

    public function testNobodyMayDoMoreThanBefore(): void
    {
        [, $output] = $this->import();
        // Readers could not write, and did not even see where members applied.
        self::assertSame([['all', ''], ['all', ''], ['', '']], array_map(fn (int $forum): array => [$this->reads('Rita', $forum), $this->writes('Rita', $forum)], [2, 3, 6]));
        self::assertStringContainsString('Readers (General & all, News, Applications, Questions, Closed, Pages).', $output);
    }

    /** A forum that wrote Russian into a database that thought it was Western European. */
    public function testReadsTextsTheDatabaseTookForOthers(): void
    {
        $db = $this->fixture->connection();
        $db->update('vb_language', ['charset' => 'windows-1251'], ['languageid' => 1]);
        $wrong = static fn (string $text): string => mb_convert_encoding(mb_convert_encoding($text, 'Windows-1251', 'UTF-8'), 'UTF-8', 'Windows-1252');
        $db->update('vb_user', ['username' => $wrong('Мира')], ['userid' => 2]);
        $db->update('vb_user', ['username' => $wrong('Бьорн')], ['userid' => 3]);
        $db->update('vb_thread', ['title' => $wrong('Добро пожаловать на форум')], ['threadid' => 1]);
        $db->update('vb_post', ['pagetext' => $wrong('Привет, [B]друзья[/B]')], ['postid' => 1]);
        $db->update('vb_usertextfield', ['pmfolders' => $wrong('a:1:{i:1;s:7:"Поездки";}')], ['userid' => 2]);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(['Мира', 'Добро пожаловать на форум', 'Привет, **друзья**'], [$this->member(2)['username'], $this->threadRow(1, 'title')['title'], $this->post(1)['message']]);
        self::assertSame(['Поездки'], static::$db->column('SELECT title FROM conversation_folders'));
        self::assertStringContainsString('though the forum wrote "windows-1251"', $output);
        self::assertGreaterThan(0, (int) $this->member(2)['avatar_version']);
    }

    /** Somebody with a password from the time forums knew no other letters than their own. */
    public function testOldPasswordsWithOtherLettersStillWork(): void
    {
        $db = $this->fixture->connection();
        $db->update('vb_user', ['password' => md5(md5((string) mb_convert_encoding('Käsekuchen für alle', 'ISO-8859-1', 'UTF-8')) . 'xyz'), 'salt' => 'xyz'], ['userid' => 2]);
        $this->import();
        $this->newClient()->login('Mira', 'Käsekuchen für alle');
    }

    public function testOldAddressesLeadOn(): void
    {
        $this->import();
        $this->assertAddresses([
            '/showthread.php?t=6' => 'thread', '/forum/showthread.php?t=6&page=2' => 'thread', '/showthread.php?threadid=6' => 'thread', '/showthread.php?6-How-do-I-pitch-it' => 'thread', '/showthread.php?6-How-do-I-pitch-it/page2' => 'thread',
            '/showthread.php/6-How-do-I-pitch-it' => 'thread', '/forum/showthread.php/6-How-do-I-pitch-it/page2' => 'thread', '/threads/6-How-do-I-pitch-it' => 'thread', '/forum/threads/6-How-do-I-pitch-it/page2' => 'thread', '/printthread.php?t=6' => 'thread',
            '/archive/index.php/t-6.html' => 'thread', '/forum/archive/index.php/t-6-p-2.html' => 'thread',
            '/showthread.php?p=9' => 'post', '/showthread.php?p=9#post9' => 'post', '/showthread.php?postid=9' => 'post', '/showthread.php?6-How-do-I-pitch-it&p=9&viewfull=1' => 'post', '/showpost.php?p=9&postcount=2' => 'post', '/threads/6-How-do-I-pitch-it?p=9' => 'post',
            '/forumdisplay.php?f=2' => 'forum', '/forumdisplay.php?forumid=2' => 'forum', '/forumdisplay.php?2-General' => 'forum', '/forumdisplay.php/2-General/page3' => 'forum', '/forums/2-General' => 'forum', '/archive/index.php/f-2.html' => 'forum',
            '/member.php?u=2' => 'member', '/member.php?2-Mira' => 'member', '/member.php/2-Mira' => 'member', '/members/2-Mira' => 'member', '/attachment.php?attachmentid=21&d=1699999000' => 'file',
        ]);
        $this->client->get('/announcement.php?f=2&a=1')->assertRedirect('/threads/' . $this->mapped('announcement', 1) . '/summer-camp');
        // What was moved left a thread of its own behind.
        self::assertStringContainsString('/threads/' . $this->mapped('thread', 1), $this->client->get('/showthread.php?t=5')->assertStatus(301)->location());
        // What is hidden here is not confirmed.
        foreach (['/showthread.php?t=3', '/showthread.php?t=7', '/threads/7-Mira-applies', '/threads/999-nothing', '/showthread.php?p=7', '/forumdisplay.php?f=4', '/forums/4-Team', '/member.php?u=999', '/blogs/6-something', '/showthread.php'] as $hidden) {
            $this->client->get($hidden)->assertStatus(404);
        }
    }

    public function testOldAddressesOfVersion5LeadOn(): void
    {
        $this->import();
        [$thread, $post] = [$this->fixture->thread(6), $this->fixture->post(9)];
        $this->assertAddresses([
            "/forum/main/general/questions/{$thread}-how-do-i-pitch-it" => 'thread', "/forum/main/general/questions/{$thread}-how-do-i-pitch-it/page2" => 'thread', "/community/forum/main/general/questions/{$thread}-how-do-i-pitch-it" => 'thread', "/node/{$thread}" => 'thread',
            // It was in another forum once.
            "/forum/main/general/{$thread}-how-do-i-pitch-it" => 'thread',
            "/forum/main/general/questions/{$thread}-how-do-i-pitch-it?p={$post}#post{$post}" => 'post', "/node/{$post}" => 'post',
            '/forum/main/general' => 'forum', '/forum/main/general/page2' => 'forum', '/node/' . $this->fixture->forum(2) => 'forum', '/member/2-mira' => 'member', '/filedata/fetch?id=' . $this->fixture->file(21) => 'file',
        ]);
        foreach (["/forum/main/general/{$this->fixture->thread(3)}-taken-away", "/forum/elsewhere/{$thread}-how-do-i-pitch-it", '/forum/main/general/999-nothing', '/node/999', '/forum/main/applications/' . $this->fixture->thread(7) . '-mira-applies'] as $hidden) {
            $this->client->get($hidden)->assertStatus(404);
        }
    }

    /**
     * @param array<string, 'thread'|'post'|'forum'|'member'|'file'> $addresses old address => what it is of
     */
    private function assertAddresses(array $addresses): void
    {
        $new = [
            'thread' => '/threads/' . $this->mapped('thread', $this->fixture->thread(6)), 'post' => '/posts/' . $this->mapped('post', $this->fixture->post(9)), 'forum' => '/forums/' . $this->mapped('forum', $this->fixture->forum(2)),
            'member' => '/members/' . $this->mapped('user', 2), 'file' => '/attachments/' . $this->mapped('attachment', $this->fixture->file(21)),
        ];
        foreach ($addresses as $old => $of) {
            $response = $this->client->get($old);
            self::assertSame(301, $response->status(), $old);
            self::assertMatchesRegularExpression('~' . preg_quote($new[$of], '~') . '(?:[/?#]|$)~', $response->location(), $old);
        }
    }

    /** What this import knows of vBulletin's tables, it knows from other tools: a column may be called otherwise. */
    public function testGoesOnWithoutWhatItCannotRead(): void
    {
        $this->fixture->connection()->execute('ALTER TABLE vb_usernote RENAME COLUMN posterid TO noted_by');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Notes about members: this stayed behind, since the old forum keeps it in another way than the import knows. There is no "posterid".', $output);

        $this->fixture->connection()->execute('ALTER TABLE vb_usernote RENAME COLUMN noted_by TO posterid');
        self::assertSame(0, $this->import()[0]);
        self::assertCount(1, $this->notesOf(3));
    }

    public function testRefusesWhatItDoesNotKnow(): void
    {
        $db = $this->fixture->connection();
        $db->update('vb_setting', ['value' => '3.0.7'], ['varname' => 'templateversion']);
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('This is vBulletin "3.0.7"; the importer reads vBulletin 3.6 to 5.', $output);
    }

    private function assertMembers(string $output): void
    {
        $member = $this->member(2);
        self::assertSame(['Mira', 'member2@old.example', 'Camper & cook', 'http://mira.example/', 'Lake & hills', 'I camp & cook.', 'See **you**'], [
            $member['username'], $member['email'], $member['custom_title'], $member['website'], $member['location'], $member['about'], $member['signature'],
        ]);
        self::assertSame(['Troll & Co', ''], [$this->member(4)['username'], $this->member(3)['custom_title']]);
        // One in a file, one from the database, one of the forum's, and none.
        self::assertSame([true, true, true, false], array_map(fn (int $id): bool => (int) $this->member($id)['avatar_version'] > 0, [1, 2, 3, 5]));
        self::assertSame([[14, 7, 1990], [3, 2, 0], [0, 0, 0], [0, 0, 0]], [$this->birthday(2), $this->birthday(3), $this->birthday(5), $this->birthday(6)]);
        self::assertSame([['followed', 0, 1], ['members', 1, 1], ['nobody', 0, 0]], array_map(fn (int $id): array => [$this->member($id)['profile_posts_from'], (int) $this->member($id)['allow_conversations'], (int) $this->member($id)['show_online']], [1, 2, 3]));
        self::assertSame(['en', 'de'], [$this->member(2)['locale'], $this->member(3)['locale']]);
        self::assertSame([['Friends & family'], ['Friends & family'], ['Readers'], ['Editors'], ['Quiet']], array_map($this->groupsOf(...), [2, 10, 5, 7, 13]));
        self::assertSame(
            [SystemGroup::Administrator->value, SystemGroup::Registered->value, SystemGroup::Moderator->value, SystemGroup::Registered->value, SystemGroup::Registered->value, SystemGroup::Registered->value],
            array_map(fn (int $id): int => (int) $this->member($id)['primary_group_id'], [1, 5, 6, 7, 12, 13]),
        );
        self::assertStringContainsString('have none here: Eddie, Half.', $output);
        self::assertSame(['valid', 'email_pending', 'moderated'], array_map(fn (int $id): string => (string) $this->member($id)['state'], [3, 8, 9]));
        self::assertSame(['admin', 'For friends'], array_values($this->row('SELECT style, description FROM user_groups WHERE id = ?', [$this->mapped('group', 14)]) ?? []));
        self::assertSame(['request', [1], [3], []], $this->groupRoles(14));
        self::assertSame([[4], []], [$this->others('user_ignores', 2), $this->others('user_ignores', 3)]);
        self::assertSame([$this->mapped('user', 2)], static::$db->ints('SELECT inviter_user_id FROM invited_members WHERE user_id = ?', [$this->mapped('user', 3)]));
        self::assertStringContainsString('Facebook (1)', $output);

        foreach (['Mira', 'Björn'] as $name) {
            $this->newClient()->login($name, VbulletinFixture::PASSWORD);
        }
        self::assertMatchesRegularExpression('/Members who must set a new password\s+11\b/', $output);

        self::assertSame(['Tent: choice, everyone, required [Dome|Tunnel & more]', 'Notes: textarea, everyone', 'Gear: text, everyone', 'Team only: text, staff'], $this->profileFields());
        self::assertSame(['Tent' => 'Tunnel & more', 'Notes' => "Two\nlines", 'Gear' => 'Stove, Kettle', 'Team only' => 'Pays late'], $this->answers(2));
        // What somebody showed only to those they knew, stays there.
        self::assertSame(['', '', []], [(string) $this->member(5)['about'], $this->member(5)['location'], $this->answers(5)]);
    }

    private function assertForums(string $output): void
    {
        $old = $this->fixture->forum(...);
        $isFive = $this->fixture->version === 5;
        $forum = $this->row('SELECT * FROM nodes WHERE id = ?', [$this->mapped('forum', $old(2))]) ?? [];
        self::assertSame(['General & all', 'All & nothing', $this->mapped('forum', $old(1)), 'forum'], [$forum['title'], $forum['description'], (int) $forum['parent_id'], $forum['node_type']]);
        self::assertSame([[true, $isFive ? 'last_post' : 'created'], [false, 'last_post']], [$this->countsAndSorts($old(2)), $this->countsAndSorts($old(3))]);
        self::assertSame('category', $this->scalar('SELECT node_type FROM nodes WHERE id = ?', [$this->mapped('forum', $old(1))]));
        self::assertSame([0, 1], array_map(fn (int $id): int => (int) $this->scalar('SELECT allow_posting FROM nodes WHERE id = ?', [$this->mapped('forum', $old($id))]), [12, 2]));
        self::assertSame([1, 0], array_map(fn (int $id): int => (int) $this->scalar('SELECT require_prefix FROM nodes WHERE id = ?', [$this->mapped('forum', $old($id))]), [8, 2]));
        // General; news members answer; the team's, and one in it; applications; questions that wait; switched off; titles alone; in one's own threads.
        $rights = fn (string $name): array => array_map(fn (int $forum): string => $this->reads($name, $old($forum)) . ':' . $this->writes($name, $old($forum)), [2, 3, 4, 9, 6, 8, 10, 11, 12]);
        self::assertSame(['all:tr', 'all:r?', ':', ':', 'own:tr', 'all:t?r', ':', 'title:', $isFive ? 'all:tr' : 'all:t'], $rights('Björn'));
        self::assertSame(['all:tr', 'all:tr', ':', ':', 'own:tr', 'all:t?r', ':', 'title:', 'all:tr'], $rights('Mira'));
        self::assertSame(['all:tr', 'all:tr', 'all:tr', 'all:tr', 'all:tr'], array_slice($rights('Moe'), 0, 5));
        self::assertSame(array_fill(0, 9, 'all:tr'), $rights('Ada'));
        self::assertStringContainsString('until you allow others: Switched off.', $output);
        self::assertStringContainsString('give them, or a group of theirs, moderation permissions there: General & all (Björn).', $output);
        $guest = $this->newClient();
        $guest->get('/forums/' . $this->mapped('forum', $old(2)) . '/general-all')->assertOk();
        $guest->get('/forums/' . $this->mapped('forum', $old(6)) . '/applications')->assertStatus(404);
        if (!$isFive) {
            self::assertSame(['link', 'https://shop.example/'], array_values($this->row('SELECT node_type, link_url FROM nodes WHERE id = ?', [$this->mapped('forum', 5)]) ?? []));
            self::assertSame(['', 'all'], [$this->reads('Mira', 7), $this->reads('Ada', 7)]);
            self::assertStringContainsString('until you allow others: Behind a password.', $output);
            self::assertStringContainsString('they cannot reply there: Closed (Registered Users).', $output);
            self::assertStringContainsString('look at these members: Rita.', $output);
        }
        // Thread 5 only led to the first, and is it now.
        self::assertSame($isFive ? [[2, $this->fixture->thread(1), 0], [3, $this->fixture->thread(1), 1]] : [[2, 1, 0], [2, 5, 0], [3, 1, 1], [3, 5, 1]], $this->watches('thread'));
        self::assertSame([[2, $old(2), 1, 'thread']], $this->watches('node'));
    }

    private function assertThreadsAndPosts(): void
    {
        [$thread, $post] = [$this->fixture->thread(...), $this->fixture->post(...)];
        $numbers = static fn (array $row): array => array_values(array_map(static fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value, $row));
        self::assertSame(['Welcome & hello', $this->mapped('user', 2), 42, 1, 0, 2, 'visible'], $numbers($this->threadRow($thread(1), 'title, user_id, view_count, is_sticky, is_locked, reply_count, state')));
        self::assertSame([0, 'A visitor', 1], $numbers($this->threadRow($thread(2), 'user_id, username, is_locked')));
        self::assertSame(['deleted', 'moderated'], [$this->threadRow($thread(3), 'state')['state'], $this->threadRow($thread(4), 'state')['state']]);
        self::assertSame(['Help & advice', 'red', $this->mapped('forum', $this->fixture->forum(8))], $numbers($this->row(
            'SELECT p.title, p.style, n.node_id FROM threads t INNER JOIN thread_prefixes p ON p.id = t.prefix_id INNER JOIN node_prefixes n ON n.prefix_id = p.id WHERE t.id = ?',
            [$this->mapped('thread', $thread(6))],
        ) ?? []));
        self::assertSame([$this->mapped('thread', $thread(1)), 'first steps'], $numbers($this->row('SELECT t.thread_id, g.name FROM thread_tags t INNER JOIN tags g ON g.id = t.tag_id') ?? []));
        self::assertSame(
            [['thread', 'Ada', self::NOW - 790, 'Off & gone'], ['post', 'Ada', self::NOW - 640, '']],
            array_map(static fn (array $row): array => [(string) $row['content_type'], (string) $row['username'], (int) $row['deleted_at'], (string) $row['reason']], static::$db->select('SELECT d.*, u.username FROM deletion_log d INNER JOIN users u ON u.id = d.user_id ORDER BY d.deleted_at')),
        );

        $file = $this->mapped('attachment', $this->fixture->file(21));
        $first = $this->post($post(1));
        self::assertSame("Welcome to the **new** board 🙂 :camp: 😠\n\n- one\n- two\n\n[attach={$file}]\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ", $first['message']);
        self::assertSame([1, self::NOW - 950, $this->mapped('user', 1), '192.0.2.7'], $numbers([$first['edit_count'], $first['last_edit_at'], $first['last_edit_user_id'], $first['ip']]));
        self::assertSame(['tent.png', $first['id'], 7], array_values($this->row('SELECT filename, content_id, view_count FROM attachments WHERE id = ?', [$file]) ?? []));
        self::assertSame(['plan.txt', $this->post($post(9))['id'], 15], array_values($this->row('SELECT filename, content_id, file_size FROM attachments WHERE id = ?', [$this->mapped('attachment', $this->fixture->file(22))]) ?? []));
        self::assertSame(
            '[quote="Mira" post=' . $first['id'] . "]\nWelcome\n[/quote]\n\nThank you, @Mira, see [the question](https://old.example/forum/showthread.php?t={$thread(6)})",
            $this->post($post(2))['message'],
        );
        self::assertSame(['From outside', 'No smilies: :camp:', "## Rules\n\nBe **kind** and *calm*"], array_map(fn (int $id): string => (string) $this->post($post($id))['message'], [3, 5, 13]));
        // Hidden threads hide their first posts, which have no state of their own.
        self::assertSame(['deleted', 'visible', 'visible', 'visible'], array_map(fn (int $id): string => (string) $this->post($post($id))['state'], [7, 5, 4, 6]));
        self::assertSame([0, 'Passer-by'], [(int) $this->post($post(5))['user_id'], $this->post($post(5))['username']]);
        self::assertSame([[$this->mapped('user', 2), 'Mira', 'Wellcome'], [$this->mapped('user', 2), 'Mira', 'Welcome']], array_map(
            static fn (array $row): array => [(int) $row['user_id'], (string) $row['username'], (string) $row['message']],
            static::$db->select('SELECT user_id, username, message FROM post_revisions WHERE post_id = ? ORDER BY created_at, id', [$first['id']]),
        ));
        self::assertSame($this->fixture->version === 5 ? [] : ['👍' => 2], $this->reactionsTo($post(1)));

        $poll = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$this->mapped('thread', $thread(1))]) ?? [];
        self::assertSame([$this->fixture->version === 5 ? 'Welcome & hello' : 'Best tent & why', 0, self::NOW - 1000 + 2000 * 86_400], $numbers([$poll['question'], $poll['max_choices'], $poll['close_at']]));
        self::assertSame(['Dome' => 2, 'Tunnel' => 1, 'None' => 0], array_map(intval(...), static::$db->pairs('SELECT label, vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$this->mapped('thread', $thread(1))])));
    }

    private function assertConversations(): void
    {
        $isFive = $this->fixture->version === 5;
        $id = $this->mapped('conversation', $this->fixture->conversation(1));
        $people = static fn (int $conversation): array => static::$db->column('SELECT u.username FROM conversation_participants p INNER JOIN users u ON u.id = p.user_id WHERE p.conversation_id = ? ORDER BY u.id', [$conversation]);
        self::assertSame(['Trip & tent', ['Mira', 'Björn']], [$this->scalar('SELECT title FROM conversations WHERE id = ?', [$id]), $people($id)]);
        $file = $isFive ? ' [attach=' . $this->mapped('attachment', $this->fixture->file(24)) . ']' : '';
        self::assertSame(['Coming?', "[quote=\"Mira\"]\nComing?\n[/quote]\n\nYes{$file}"], static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY created_at', [$id]));
        if ($isFive) {
            self::assertSame('route.txt', $this->conversationFile($id)['filename']);
        } else {
            self::assertSame(['Trips'], static::$db->column('SELECT f.title FROM conversation_participants p INNER JOIN conversation_folders f ON f.id = p.folder_id WHERE p.conversation_id = ? AND p.user_id = ?', [$id, $this->mapped('user', 2)]));
        }
        // Whoever got one without the others knowing has a conversation without them. Ada kept no copy.
        self::assertSame(['Ada', 'Mira', 'Björn'], $people($this->mapped('conversation', $this->fixture->conversation(3))));
        if (!$isFive) {
            self::assertSame(['Ada', 'Rita'], $people($this->mapped('conversation', $this->fixture->conversation(3, 1))));
        }
        self::assertSame($isFive ? 2 : 3, (int) $this->scalar('SELECT COUNT(*) FROM conversations'));
    }

    private function assertVisitorMessagesAndAnnouncements(string $output): void
    {
        self::assertSame([['Björn', 'Nice *tent*', '192.0.2.7']], array_map(static fn (array $row): array => [(string) $row['username'], (string) $row['message'], (string) $row['ip']], static::$db->select('SELECT username, message, ip FROM profile_posts')));
        self::assertMatchesRegularExpression('/Messages on profiles not everybody could see, left behind\s+1\b/', $output);
        self::assertSame([['Summer camp', 'In **July**', 1, 1], ['New here?', 'Read this', 1, 1]], array_map(
            static fn (array $row): array => [(string) $row['title'], (string) $row['message'], (int) $row['is_sticky'], (int) $row['is_locked']],
            static::$db->select("SELECT t.title, p.message, t.is_sticky, t.is_locked FROM import_map m INNER JOIN threads t ON t.id = m.new_id INNER JOIN posts p ON p.id = t.first_post_id WHERE m.content_type = 'announcement' ORDER BY m.old_id"),
        ));
        self::assertMatchesRegularExpression('/Social groups, left behind\s+1\b/', $output);
    }

    private function assertTeam(string $output): void
    {
        self::assertSame([[4, 0, 'Trolling & worse'], [10, self::NOW + 86_400 * 1200, '']], array_map(
            static fn (array $row): array => [(int) $row['old_id'], (int) $row['expires_at'], (string) $row['reason']],
            static::$db->select("SELECT m.old_id, b.expires_at, b.reason FROM bans b INNER JOIN import_map m ON m.new_id = b.user_id AND m.content_type = 'user' ORDER BY m.old_id"),
        ));
        self::assertSame([
            ['reason' => 'Spamming', 'by' => 'Ada', 'about' => 'Welcome & hello', 'note' => "In vBulletin it counted 3 points.\nSecond time"],
            ['reason' => 'Spamming', 'by' => 'Ada', 'note' => 'In vBulletin it counted 1 point.', 'state' => 'withdrawn by Moe'],
        ], $this->warningsOf(3));
        self::assertSame(['Bad & rude', 'Former member', 'expired'], [$this->warningsOf(4)[0]['reason'], $this->warningsOf(4)[0]['by'], $this->warningsOf(4)[0]['state']]);
        self::assertSame(["Ada: Careful\n\nAsked twice"], $this->notesOf(3));
        self::assertSame([0 => 'Newbie', 30 => 'Regular'], $this->titleLadder());
        self::assertSame([['boss', 'chief'], ['spam.example']], [$this->addedLines(Setting::ReservedUsernames), $this->addedLines(Setting::BlockedEmailDomains)]);
        self::assertMatchesRegularExpression('/(?:Reputation for posts|Likes), whose givers not everybody saw, left behind\s+2\b/', $output);
    }

    /** @return list<string> the groups of the forum's own a member is in */
    private function groupsOf(int $oldId): array
    {
        return array_map(strval(...), static::$db->column('SELECT g.title FROM user_group_members m INNER JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.is_system = ? ORDER BY g.title', [$this->mapped('user', $oldId), false]));
    }
}
