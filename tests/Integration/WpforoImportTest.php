<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\Connection;
use Inferno\Tests\Support\TestDatabase;
use Inferno\Tests\Support\WpforoFixture;
use Inferno\User\SystemGroup;
use Override;

final class WpforoImportTest extends ImportTestCase
{
    private const int NOW = WpforoFixture::NOW;
    /** What the import adds to the numbers of the second board. */
    private const int SECOND = 20_000_000_000;

    private WpforoFixture $fixture;
    /** @var list<string>|null where the website's database is, if not in the fixture's file */
    private ?array $source = null;

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = WpforoFixture::create();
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
        $this->fixture->moreBoards();
        // Where guests see the websites of members, and posts of the newly registered wait.
        $db = $this->fixture->connection();
        $db->update('wp_wpforo_usergroups', ['cans' => serialize(WpforoFixture::rights(['vprf', 'vmw', 'vml', 'vmam', 'vmo', 'vmt', 'vms', 'va']))], ['groupid' => 4]);
        $db->update('wp_wpforo_usergroups', ['cans' => serialize(WpforoFixture::rights(['vprf', 'vmw', 'vml', 'vmam', 'vmo', 'vmt', 'vms', 'va']))], ['groupid' => 3]);
    }

    #[Override]
    protected function source(): string
    {
        return 'wpforo';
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

    /** @return array<string, mixed> */
    private function topic(int $oldId): array
    {
        return $this->row('SELECT * FROM threads WHERE id = ?', [$this->mapped('thread', $oldId)]) ?? self::fail("Topic {$oldId} was not imported.");
    }

    /** @return array<string, mixed> */
    private function forum(int $oldId): array
    {
        return $this->row('SELECT * FROM nodes WHERE id = ?', [$this->mapped('forum', $oldId)]) ?? self::fail("Forum {$oldId} was not imported.");
    }

    /** @return array<string, mixed> */
    private function written(int $oldId): array
    {
        return $this->row('SELECT * FROM posts WHERE id = ?', [$this->mapped('post', $oldId)]) ?? self::fail("Post {$oldId} was not imported.");
    }

    public function testImportsMembersWithTheirGroupsAndProfiles(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertMembers($output);
        $this->newClient()->login('mira@old.example', 'Mira-pass-1234')->assertRedirect('/');
    }

    private function assertMembers(string $output): void
    {
        self::assertStringContainsString('Import complete.', $output);
        self::assertStringNotContainsString('top-secret-value', $output);
        self::assertStringNotContainsString('anna@secret.example', $output);
        [$registered, $administrator, $moderator] = [SystemGroup::Registered->value, SystemGroup::Administrator->value, SystemGroup::Moderator->value];

        $mira = $this->member(2);
        self::assertSame(['Mira B.', 'mira@old.example', 'de', 'Camp & fire', 'Germany', 'Asia/Kolkata', $registered], [$mira['username'], $mira['email'], $mira['locale'], $mira['custom_title'], $mira['location'], $mira['timezone'], (int) $mira['primary_group_id']]);
        self::assertSame(["I like tents & stars.\nAnd rain.", '**Cheers**, Mira'], [$mira['about'], $mira['signature']]);
        self::assertSame([self::NOW - 1000 * 86400 + 2, self::NOW + 9000], [(int) $mira['created_at'], (int) $mira['last_activity_at']]);
        self::assertSame([1, 0, ''], [(int) $mira['avatar_version'], (int) $this->member(3)['avatar_version'], $this->member(3)['custom_title']]);
        // Guests did not see her website: it is in a field for members, not where everybody looks.
        self::assertSame('', $mira['website']);
        self::assertSame(['Occupation: text, everyone', 'Website: url, members', 'Facebook: text, everyone'], $this->profileFields());
        self::assertSame(['Occupation' => 'Baker & cook', 'Website' => 'https://mira.example/', 'Facebook' => 'https://facebook.com/mira'], $this->answers(2));
        self::assertStringContainsString('what the fields were: field_tent.', $output);

        // Administrators of the website may do everything in its forum.
        self::assertSame([$administrator, $moderator, $administrator], [(int) $this->member(1)['primary_group_id'], (int) $this->member(3)['primary_group_id'], (int) $this->member(13)['primary_group_id']]);
        self::assertSame(['Customer', 'Helpers & friends', 'Newcomers'], array_map(strval(...), static::$db->column(
            "SELECT g.title FROM user_groups g INNER JOIN import_map m ON m.new_id = g.id AND m.content_type = 'group' WHERE g.is_system = ? ORDER BY g.title",
            [false],
        )));
        self::assertSame(['green', 'Know everything.'], array_values($this->row('SELECT style, description FROM user_groups WHERE id = ?', [$this->mapped('group', 6)]) ?? []));
        $groups = fn (int $member): array => array_map(strval(...), static::$db->column('SELECT g.title FROM user_group_members m INNER JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.is_system = ? ORDER BY g.title', [$this->mapped('user', $member), false]));
        self::assertSame([['Helpers & friends'], ['Customer'], ['Newcomers'], []], [$groups(2), $groups(4), $groups(10), $groups(12)]);
        self::assertStringContainsString('These groups could moderate or administer something. That was not carried over: give them permissions for it, in the forums where they should have them: Helpers & friends.', $output);

        // One waits for the team here, too; one wrote, but never answered the mail.
        self::assertSame(['moderated', 'email_pending', 'valid'], [$this->member(8)['state'], $this->member(11)['state'], $this->member(5)['state']]);
        // The shop's customer, the spammer and somebody who only ever registered stay behind.
        self::assertSame([0, 0, 0], [$this->mapped('user', 6), $this->mapped('user', 7), $this->mapped('user', 9)]);
        self::assertMatchesRegularExpression('/Accounts of the website that never had to do with the forum, left behind\s+3\b/', $output);
        self::assertSame([$this->mapped('user', 5)], array_map(intval(...), static::$db->column('SELECT user_id FROM bans')));
        self::assertSame([[$this->mapped('user', 12), $this->mapped('user', 2)]], array_map(static fn (array $row): array => [(int) $row['user_id'], (int) $row['followed_user_id']], static::$db->select('SELECT user_id, followed_user_id FROM member_follows')));
    }

    public function testImportsForumsWithWhoMayReadAndWrite(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertForums($output);
        // The only board is the board itself, and no category above its forums.
        self::assertSame([0, 'category', '', 0], [(int) $this->forum(10)['parent_id'], $this->forum(10)['node_type'], $this->forum(10)['language'], $this->mapped('forum', 9_999_999_999)]);
    }

    private function assertForums(string $output): void
    {
        $general = $this->forum(11);
        self::assertSame(['General & more', 'Everything else', 'forum', $this->mapped('forum', 10), 'discussions'], [$general['title'], $general['description'], $general['node_type'], (int) $general['parent_id'], $general['forum_mode']]);
        self::assertSame(['questions', $this->mapped('forum', 11)], [$this->forum(12)['forum_mode'], (int) $this->forum(15)['parent_id']]);
        self::assertTrue((int) $this->forum(16)['display_order'] < (int) $this->forum(10)['display_order']);

        // Registered members, helpers, customers, newcomers and the team.
        $rights = fn (string $member): array => array_map(fn (int $forum): string => $this->reads($member, $forum) . '/' . $this->writes($member, $forum), [11, 12, 13, 14, 15, 17]);
        self::assertSame(['all/tr', 'all/tr', '/', 'own/tr', 'all/tr', 'all/'], $rights('Nina'));
        self::assertSame(['all/tr', 'all/tr', 'all/', 'all/tr', 'all/tr', 'all/'], $rights('Mira B.'));
        self::assertSame(['all/tr', 'all/tr', '/', 'own/tr', 'all/t', 'all/'], $rights('Lena'));
        self::assertSame(['all/tr', 'all/', '/', 'own/', 'all/', 'all/'], $rights('Tara'));
        self::assertSame(['all/tr', 'all/tr', 'all/tr', 'all/tr', 'all/tr', 'all/tr'], $rights('Jonas'));
        self::assertStringContainsString('reply only in topics of their own. A forum here knows neither, so they may do less there than before: Small talk (Customer).', $output);
        self::assertStringContainsString('Here it does not wait: Newcomers (General & more).', $output);

        $guest = $this->newClient();
        $guest->get('/')->assertOk()->assertSee('General &amp; more')->assertSee('Latest news')->assertDontSee('Help desk');
        $this->page($guest, '/forums/' . $this->mapped('forum', 13) . '/team')->assertStatus(404);
    }

    public function testImportsTopicsAndPosts(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertTopics($output);
        $this->assertPosts($output);
    }

    private function assertTopics(string $output): void
    {
        $topic = $this->topic(40);
        self::assertSame(['Where do you camp? & why', 'visible', self::NOW, 77, $this->mapped('user', 2)], [$topic['title'], $topic['state'], (int) $topic['created_at'], (int) $topic['view_count'], (int) $topic['user_id']]);
        self::assertSame('Trip', $this->scalar('SELECT title FROM thread_prefixes WHERE id = ?', [$topic['prefix_id']]));
        self::assertSame([$this->mapped('forum', 11)], array_map(intval(...), static::$db->column('SELECT node_id FROM node_prefixes')));
        self::assertSame(['lakes'], array_map(strval(...), static::$db->column('SELECT t.name FROM thread_tags x INNER JOIN tags t ON t.id = x.tag_id WHERE x.thread_id = ? ORDER BY t.name', [$topic['id']])));
        self::assertSame([1, 0, 0, 1], [(int) $this->topic(41)['is_sticky'], (int) $this->topic(41)['is_locked'], (int) $this->topic(42)['is_sticky'], (int) $this->topic(42)['is_locked']]);
        self::assertSame(['moderated', 0, 'Anna & Tom'], [$this->topic(43)['state'], (int) $this->topic(43)['user_id'], $this->topic(43)['username']]);

        // A private topic is the team's now; one in a forum for tickets stays its author's.
        self::assertSame('deleted', $this->topic(45)['state']);
        self::assertSame('It was private in the old forum.', $this->scalar("SELECT reason FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$this->topic(45)['id']]));
        self::assertSame('visible', $this->topic(46)['state']);
        self::assertMatchesRegularExpression('/Private threads, which only the team sees now \(they are deleted here\)\s+1\b/', $output);

        self::assertSame(['question', $this->mapped('post', 211)], [$this->topic(50)['thread_type'], (int) $this->topic(50)['solution_post_id']]);
        self::assertSame(['question', 0], [$this->topic(51)['thread_type'], (int) $this->topic(51)['solution_post_id']]);
        self::assertMatchesRegularExpression('/Further answers marked as the solution of a question, which has one here\s+1\b/', $output);
        self::assertMatchesRegularExpression('/Topics marked as solved without naming the answer, which is what solves a question here\s+1\b/', $output);
        self::assertSame([0, 0], [$this->mapped('thread', 47), $this->mapped('post', 205)]);
        self::assertStringContainsString('wpforo_pms', $output);
        self::assertStringContainsString('what the fields were: tent_size.', $output);
    }

    private function assertPosts(string $output): void
    {
        $first = $this->written(140);
        $attachments = array_map(intval(...), static::$db->column("SELECT id FROM attachments WHERE content_type = 'post' AND content_id = ? ORDER BY id", [$first['id']]));
        self::assertCount(2, $attachments);
        self::assertSame("We were at the lake 🙂\n\n[attach={$attachments[0]}]\n@Jonas knows\n\n```\nif (\$a < 1) [quote]\n```\n\n[attach={$attachments[1]}]", $first['message']);
        // The time wpForo put before a file's name is gone from it.
        self::assertSame(['lake.jpg', 'our-tent.jpg'], array_map(strval(...), static::$db->column("SELECT filename FROM attachments WHERE content_type = 'post' AND content_id = ? ORDER BY id", [$first['id']])));
        self::assertSame([2, self::NOW + 120, $this->mapped('user', 3)], [(int) $first['edit_count'], (int) $first['last_edit_at'], (int) $first['last_edit_user_id']]);

        $reply = $this->written(200);
        self::assertSame("[quote=\"Mira B.\" post={$first['id']}]\nat the lake\n[/quote]\n\nWhich one, @\"Mira B.\"?\n\n[spoiler=\"Mine\"]\nThe **blue** one\n[/spoiler]", $reply['message']);
        self::assertSame([1, self::NOW + 1050], [(int) $reply['edit_count'], (int) $reply['last_edit_at']]);
        self::assertSame(["[quote=\"Jonas\" post={$reply['id']}]\nThe blue one\n[/quote]\n\nYes.", 'Anna', 0], [$this->written(201)['message'], $this->written(201)['username'], (int) $this->written(201)['user_id']]);
        self::assertSame(['deleted', 'moderated'], [$this->written(202)['state'], $this->written(203)['state']]);
        // The first post stays first, also before an older one from a topic merged into this.
        self::assertSame([0, 1, self::NOW + 1], [(int) $first['position'], (int) $this->written(39)['position'], (int) $this->written(39)['created_at']]);

        $listed = $this->written(204);
        $files = array_map(strval(...), static::$db->column("SELECT filename FROM attachments WHERE content_type = 'post' AND content_id = ? ORDER BY filename", [$listed['id']]));
        self::assertSame(['lake.jpg', 'packing-list.txt'], $files);
        self::assertStringEndsWith("\n\n[gone.pdf](https://camp.example/wp-content/uploads/" . ($this->fixture->prefix === 'wp_' ? '' : 'sites/2/') . 'wpforo/default_attachments/gone.pdf)', (string) $listed['message']);
        self::assertMatchesRegularExpression('/Attachments posts name that no longer exist\s+1\b/', $output);
        $this->page($this->newClient(), '/threads/' . $this->topic(40)['id'] . '/where-do-you-camp-why')->assertOk()->assertSee('packing-list.txt')->assertDontSee('For Mira alone.')->assertDontSee('Waits.');

        // An answer has votes, everything else likes.
        self::assertSame([1, 2, 0], [(int) $this->written(210)['vote_count'], (int) $this->written(211)['vote_count'], (int) $this->written(212)['vote_count']]);
        $reactions = fn (int $post): array => array_map(static fn (array $row): string => $row['username'] . ' ' . $row['emoji'], static::$db->select(
            'SELECT u.username, r.emoji FROM post_reactions p INNER JOIN users u ON u.id = p.user_id INNER JOIN reactions r ON r.id = p.reaction_id WHERE p.post_id = ? ORDER BY u.username',
            [$this->mapped('post', $post)],
        ));
        self::assertSame([['Jonas 👍'], ['Mira B. ❤️'], ['Mira B. 👍'], ['Mira B. 👍'], []], [$reactions(140), $reactions(200), $reactions(212), $reactions(150), $reactions(211)]);
        self::assertMatchesRegularExpression('/Dislikes and votes against posts, left behind\s+1\b/', $output);
    }

    public function testImportsWhatMembersKeepAnEyeOnAndWroteInBuddypress(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        [$mira, $jonas, $nina] = array_map(fn (int $member): int => $this->mapped('user', $member), [2, 3, 12]);
        self::assertSame([[$jonas, $this->mapped('thread', 40), 1]], array_map(static fn (array $row): array => array_map(intval(...), array_values($row)), static::$db->select('SELECT user_id, thread_id, notify_email FROM thread_watches')));
        self::assertSame([
            [$mira, $this->mapped('forum', 11), 'thread', 0], [$jonas, $this->mapped('forum', 10), 'message', 1], [$jonas, $this->mapped('forum', 16), 'message', 1], [$nina, $this->mapped('forum', 12), 'message', 0],
        ], array_map(
            static fn (array $row): array => [(int) $row['user_id'], (int) $row['node_id'], $row['notify_on'], (int) $row['include_children']],
            static::$db->select('SELECT w.user_id, w.node_id, w.notify_on, w.include_children FROM node_watches w INNER JOIN import_map m ON m.new_id = w.node_id AND m.content_type = ? ORDER BY w.user_id, m.old_id', ['forum']),
        ));
        self::assertMatchesRegularExpression('/Subscriptions of guests by e-mail, left behind\s+1\b/', $output);
        self::assertSame([[$nina, $this->mapped('post', 200), self::NOW + 3000]], array_map(static fn (array $row): array => array_map(intval(...), array_values($row)), static::$db->select('SELECT user_id, post_id, created_at FROM bookmarks')));

        self::assertSame(["It's **on**?"], array_map(strval(...), static::$db->column('SELECT message FROM conversation_messages')));
        self::assertSame(['Off to the lake'], array_map(strval(...), static::$db->column('SELECT message FROM profile_posts')));
        self::assertSame($mira, (int) $this->scalar('SELECT inviter_user_id FROM invited_members WHERE user_id = ?', [$nina]));
    }

    public function testSeveralBoardsAreCategoriesOfTheirOwn(): void
    {
        $this->fixture->moreBoards();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertBoards($output);
    }

    private function assertBoards(string $output): void
    {
        [$camp, $german, $old] = [$this->forum(9_999_999_999), $this->forum(self::SECOND + 9_999_999_999), $this->forum(30_000_000_000 + 9_999_999_999)];
        self::assertSame(['Camp', 'Talk & tents', 'category', 0, 'en'], [$camp['title'], $camp['description'], $camp['node_type'], (int) $camp['parent_id'], $camp['language']]);
        self::assertSame(['Lager', 'category', 'de'], [$german['title'], $german['node_type'], $german['language']]);
        // What was a category there is a forum in one here, which nobody writes in.
        self::assertSame([(int) $camp['id'], 'forum', 0], [(int) $this->forum(10)['parent_id'], $this->forum(10)['node_type'], (int) $this->forum(10)['allow_posting']]);
        self::assertSame((int) $german['id'], (int) $this->forum(self::SECOND + 10)['parent_id']);
        self::assertStringContainsString('Here they are for those who read them, who find others in their preferences: Camp (en), Lager (de), Old camp (en).', $output);

        // Each board counts from one.
        self::assertSame(['Where do you camp? & why', 'Hallo'], [$this->topic(40)['title'], $this->topic(self::SECOND + 40)['title']]);
        $first = $this->written(self::SECOND + 140);
        self::assertSame(1, (int) $first['attach_count']);
        self::assertSame("[quote=\"Nina\" post={$first['id']}]\nGuten Tag.\n[/quote]\n\nHallo Nina!", $this->written(self::SECOND + 200)['message']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM post_reactions WHERE post_id = ?', [$this->mapped('post', self::SECOND + 200)]));
        self::assertSame([$this->mapped('post', self::SECOND + 140)], array_map(intval(...), static::$db->column('SELECT post_id FROM bookmarks WHERE user_id = ?', [$this->mapped('user', 2)])));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM node_watches WHERE user_id = ? AND node_id = ? AND include_children = ?', [$this->mapped('user', 12), $german['id'], true]));

        // A board that was switched off is nobody's but the administrators'.
        self::assertSame(['', '', 'all'], [$this->reads('Nina', 30_000_000_011), $this->reads('Jonas', 30_000_000_011), $this->reads('Otto', 30_000_000_011)]);
        self::assertSame('Old camp', $old['title']);
        self::assertStringContainsString('Here only administrators see them until you say who else may: Old camp.', $output);
        self::assertSame(['all/tr', ''], [$this->reads('Nina', self::SECOND + 11) . '/' . $this->writes('Nina', self::SECOND + 11), $this->reads('Tara', 13)]);
    }

    public function testReadsWhatVersionsOneKeptInOtherWays(): void
    {
        $this->fixture->versionOne();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(['Helpers & friends'], array_map(strval(...), static::$db->column('SELECT g.title FROM user_group_members m INNER JOIN user_groups g ON g.id = m.group_id WHERE m.user_id = ? AND g.is_system = ?', [$this->mapped('user', 2), false])));
        self::assertSame(['Occupation' => 'Baker & cook', 'Website' => 'https://tents.example/', 'ICQ' => '12345'], $this->answers(2));
        self::assertSame(['questions', 'category'], [$this->forum(12)['forum_mode'], $this->forum(10)['node_type']]);
        self::assertSame([0, 1, 1, 1], [
            (int) $this->written(210)['vote_count'], (int) $this->written(211)['vote_count'], (int) $this->scalar('SELECT COUNT(*) FROM post_reactions WHERE post_id = ?', [$this->mapped('post', 140)]),
            (int) $this->scalar('SELECT COUNT(*) FROM post_reactions WHERE post_id = ?', [$this->mapped('post', 212)]),
        ]);
        self::assertMatchesRegularExpression('/Dislikes and votes against posts, left behind\s+1\b/', $output);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM bookmarks'));

        // Profiles were below the forum, and administrators could have numbers in their addresses.
        $client = $this->newClient();
        $client->get('/foren/general/where-do-you-camp/')->assertRedirect('/threads/' . $this->topic(40)['id'] . '/where-do-you-camp-why');
        self::assertStringStartsWith('/members/' . $this->mapped('user', 2), (string) $client->get('/foren/profil/2/')->header('Location'));
    }

    public function testOldAddressesLeadOn(): void
    {
        $this->fixture->moreBoards();
        $this->import();
        $client = $this->newClient();
        $where = static fn (string $address): string => (string) $client->get($address)->header('Location');
        $thread = fn (int $topic): string => '/threads/' . $this->mapped('thread', $topic) . '/';
        self::assertStringStartsWith($thread(40), $where('/community/general/where-do-you-camp/'));
        self::assertStringStartsWith($thread(40), $where('/community/general/where-do-you-camp/paged/2/'));
        self::assertStringStartsWith($thread(40), $where('/blog/community/general/where-do-you-camp'));
        self::assertStringStartsWith($thread(40), $where('/community/topicid/40/'));
        self::assertSame('/posts/' . $this->mapped('post', 200), $where('/community/postid/200/'));
        self::assertStringStartsWith('/forums/' . $this->mapped('forum', 11) . '/', $where('/community/general/'));
        self::assertStringStartsWith('/members/' . $this->mapped('user', 2), $where('/participant/mira-b/activity/'));
        // The same numbers on another board are another post and thread.
        static::$db->update('users', ['password_hash' => password_hash('Nina-pass-1234', PASSWORD_BCRYPT, ['cost' => 4])], ['id' => $this->mapped('user', 12)]);
        $nina = $this->newClient();
        $nina->login('Nina', 'Nina-pass-1234')->assertRedirect('/');
        self::assertSame('/posts/' . $this->mapped('post', self::SECOND + 200), (string) $nina->get('/forum-de/postid/200/')->header('Location'));
        self::assertStringStartsWith($thread(self::SECOND + 40), (string) $nina->get('/forum-de/topicid/40/')->header('Location'));
        // A topic that is gone leads to where it was.
        self::assertStringStartsWith('/forums/' . $this->mapped('forum', 11) . '/', $where('/community/general/no-such-topic/'));
        // What a visitor may not see is not found.
        foreach (['/forum-de/topicid/40/', '/community/help-desk/my-account/', '/community/general/between-us/', '/community/postid/202/', '/old/long-ago/once/', '/community/postid/99999/', '/elsewhere/general/'] as $hidden) {
            $client->get($hidden)->assertStatus(404);
        }
    }

    public function testImportsOneWebsiteOfANetwork(): void
    {
        $this->fixture->remove();
        $this->fixture = WpforoFixture::create('wp_2_');
        [$code, $output] = $this->import(['--prefix=wp_2_']);
        self::assertSame(0, $code, $output);
        $this->assertMembers($output);
        $this->assertForums($output);
        $this->assertTopics($output);
        $this->assertPosts($output);
    }

    public function testImportsFromMariadb(): void
    {
        if (static::$db->driver() !== 'mysql') {
            self::markTestSkipped('Runs beside the board on MariaDB.');
        }
        // WordPress's tables beside the board's, written outside the test's transaction for the import to see them.
        $credentials = TestDatabase::credentials();
        $wordpress = Connection::fromConfig(['driver' => 'mysql', ...$credentials]);
        try {
            $this->fixture->write($wordpress);
            $this->fixture->moreBoards($wordpress);
            $this->source = ['--db=mysql', "--db-host={$credentials['host']}", "--db-port={$credentials['port']}", "--db-name={$credentials['database']}", "--db-user={$credentials['username']}", "--db-pass={$credentials['password']}"];
            [$code, $output] = $this->import();
            self::assertSame(0, $code, $output);
            $this->assertMembers($output);
            $this->assertTopics($output);
            $this->assertPosts($output);
            $this->assertBoards($output);
        } finally {
            $this->fixture->drop($wordpress);
        }
    }

    public function testAnImportThatGoesOnAddsNothingTwice(): void
    {
        $this->fixture->moreBoards();
        $this->import();
        $counts = fn (): array => array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), [
            'users', 'user_groups', 'nodes', 'threads', 'posts', 'attachments', 'conversations', 'profile_posts', 'thread_watches', 'node_watches', 'bookmarks', 'post_reactions', 'post_votes', 'import_names', 'profile_fields', 'thread_prefixes', 'deletion_log',
            'member_follows',
        ]);
        $before = $counts();
        // As if it had stopped in the middle of the second board.
        foreach (['post' => self::SECOND + 200, 'thread' => 30_000_000_040] as $kind => $last) {
            $table = "{$kind}s";
            static::$db->delete($table, ['id' => $this->mapped($kind, $last)]);
            static::$db->execute("DELETE FROM import_map WHERE content_type = ? AND old_id >= ?", [$kind, $last]);
        }
        static::$db->execute('DELETE FROM posts WHERE thread_id NOT IN (SELECT id FROM threads)');
        static::$db->execute('DELETE FROM post_reactions WHERE post_id NOT IN (SELECT id FROM posts)');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame($before, $counts());
    }

    public function testModeratorsWithLessThanAllOfItAreNone(): void
    {
        $db = $this->fixture->connection();
        $db->update('wp_wpforo_accesses', ['cans' => serialize(WpforoFixture::rights(['vf', 'vt', 'vr', 'ct', 'cr', 'et', 'er', 'mt', 'cot', 's']))], ['access' => 'moderator']);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(SystemGroup::Registered->value, (int) $this->member(3)['primary_group_id']);
        self::assertStringContainsString('so they are ordinary groups now, without any such power: Moderator.', $output);
    }

    public function testForumsOfABoardThatIsOnTheListNoMoreAreNobodys(): void
    {
        $this->fixture->moreBoards();
        $this->fixture->connection()->execute('DELETE FROM wp_wpforo_boards WHERE boardid = 0');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Here only administrators see them until you say who else may: Forum, Old camp.', $output);
        self::assertSame(['', 'all', 'all'], [$this->reads('Nina', 11), $this->reads('Otto', 11), $this->reads('Nina', self::SECOND + 11)]);
    }

    public function testShowsNobodyMoreOfMembersThanBefore(): void
    {
        $db = $this->fixture->connection();
        // Guests could not open profiles, and saw neither avatars nor signatures.
        $db->update('wp_wpforo_usergroups', ['cans' => serialize(WpforoFixture::rights(['vmw', 'vml', 'vmo', 'vmt', 'vmam', 'vmsn']))], ['groupid' => 4]);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $mira = $this->member(2);
        self::assertSame(['', '', '', '', 'Camp & fire', 0], [(string) $mira['signature'], $mira['location'], $mira['website'], (string) $mira['about'], $mira['custom_title'], (int) $mira['avatar_version']]);
        self::assertSame(['Occupation: text, members', 'Website: url, members', 'Location: text, members', 'About me: textarea, members', 'Facebook: text, members'], $this->profileFields());
        self::assertSame("I like tents & stars.\nAnd rain.", $this->answers(2)['About me']);
        self::assertStringContainsString('Not everybody could see avatars and signatures of members in the old forum.', $output);
    }

    public function testWhatNewcomersWroteWaitsWhereItDid(): void
    {
        $db = $this->fixture->connection();
        $db->update('wp_wpforo_usergroups', ['cans' => serialize(WpforoFixture::rights(['vprf']))], ['groupid' => 3]);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(['t?r?', 'tr', 'tr', 't?r?'], [$this->writes('Nina', 11), $this->writes('Lena', 11), $this->writes('Mira B.', 11), $this->writes('Tara', 11)]);
        // Where members did not see each other's signatures, places and titles, nobody does here.
        $mira = $this->member(2);
        self::assertSame(['', '', '', ''], [(string) $mira['signature'], $mira['location'], $mira['custom_title'], (string) $mira['about']]);
        self::assertSame([], $this->answers(2));
    }

    public function testSaysWhatKeepsItFromStarting(): void
    {
        $db = $this->fixture->connection();
        $db->execute('ALTER TABLE wp_wpforo_profiles DROP COLUMN online_time');
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('This forum is from before wpForo 1.5.', $output);
        $db->execute('DROP TABLE wp_wpforo_forums');
        self::assertStringContainsString("wpForo's forums are missing: there is no table wp_wpforo_forums.", $this->import()[1]);
        $db->execute('DROP TABLE wp_wpforo_usergroups');
        self::assertStringContainsString('This WordPress has no wpForo', $this->import()[1]);
    }

    public function testFilesStayBehindWithoutTheWebsitesDirectory(): void
    {
        [$code, $output] = $this->import(['--path=']);
        self::assertSame(0, $code, $output);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
        self::assertStringContainsString('Avatars were not imported', $output);
        self::assertStringContainsString('Files and images of posts were not imported', $output);
        self::assertStringEndsWith('![](https://camp.example/wp-content/uploads/wpforo/default_attachments/1699999000-our-tent.jpg)', (string) $this->written(140)['message']);
    }
}
