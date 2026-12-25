<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Database\Connection;
use Inferno\Settings\Setting;
use Inferno\Tests\Support\BbpressFixture;
use Inferno\Tests\Support\TestDatabase;
use Inferno\User\SystemGroup;
use Override;

final class BbpressImportTest extends ImportTestCase
{
    private const int NOW = BbpressFixture::NOW;

    private BbpressFixture $fixture;
    /** @var list<string>|null where the website's database is, if not in the fixture's file */
    private ?array $source = null;

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = BbpressFixture::create();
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
        $this->fixture->later();
    }

    #[Override]
    protected function source(): string
    {
        return 'bbpress';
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

    public function testImportsMembersWithTheirPasswordsAndProfiles(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertMembers($output);

        // WordPress's own hashes, those of its first years and of a forum that had moved to bbPress keep working, and become the board's own on sign-in.
        $this->newClient()->login('mira@old.example', 'Mira-pass-1234')->assertRedirect('/');
        self::assertStringStartsWith('$argon2id$', $this->member(2)['password_hash']);
        $this->newClient()->login('Jonas', 'it\'s "5\\')->assertRedirect('/');
        $this->newClient()->login('Lena', 'Lena-pass-1234')->assertRedirect('/');
        $this->newClient()->login('paul', 'Paul-pass-1234')->assertRedirect('/');
        $this->newClient()->login('paul', 'Paul-pass-12345')->assertRedirect('/login');
    }

    private function assertMembers(string $output): void
    {
        self::assertStringContainsString('Import complete.', $output);
        self::assertStringNotContainsString('top-secret-value', $output);
        self::assertStringNotContainsString('anna@secret.example', $output);
        [$guest, $registered, $administrator, $moderator] = [SystemGroup::Guest->value, SystemGroup::Registered->value, SystemGroup::Administrator->value, SystemGroup::Moderator->value];
        self::assertNotSame($guest, $registered);

        self::assertSame(['Admin 2', $administrator], [$this->member(1)['username'], (int) $this->member(1)['primary_group_id']]);
        $mira = $this->member(2);
        self::assertSame(['Mira B.', 'mira@old.example', 'de', 'https://mira.example/', $registered], [$mira['username'], $mira['email'], $mira['locale'], $mira['website'], (int) $mira['primary_group_id']]);
        self::assertSame(["I like tents & stars.\nAnd rain.", '**Cheers**, Mira'], [$mira['about'], $mira['signature']]);
        // Registered then; last seen by BuddyPress after her last post.
        self::assertSame([self::NOW - 1000 * 86400 + 2, self::NOW + 1400], [(int) $mira['created_at'], (int) $mira['last_activity_at']]);
        self::assertSame([1, 1, 0], [(int) $mira['avatar_version'], (int) $this->member(3)['avatar_version'], (int) $this->member(4)['avatar_version']]);
        self::assertFileExists($this->fixture->directory . '/target/public/data/avatars/0/' . $mira['id'] . '-lg.webp');
        self::assertSame($moderator, (int) $this->member(3)['primary_group_id']);

        // An e-mail address is no name to show.
        self::assertSame(['paul', 'Tara', $registered], [$this->member(9)['username'], $this->member(10)['username'], (int) $this->member(10)['primary_group_id']]);
        self::assertSame(['disabled', ''], [$this->member(8)['state'], $this->member(1)['password_hash']]);
        // The shop's customer and the spammer of whom nothing came along stay behind.
        self::assertSame([0, 0], [$this->mapped('user', 6), $this->mapped('user', 7)]);
        self::assertMatchesRegularExpression('/Accounts of the website that never had to do with the forum, left behind\s+2\b/', $output);
        self::assertStringContainsString('3 members signed in to the website with another name', $output);
        self::assertStringContainsString('google (1)', $output);
        $banned = array_map(intval(...), static::$db->column('SELECT user_id FROM bans ORDER BY user_id'));
        self::assertSame([$this->mapped('user', 5), $this->mapped('user', 11)], $banned);
        self::assertSame(['campmaster', 'www', 'web'], array_values(array_intersect(['campmaster', 'www', 'web'], $this->addedLines(Setting::ReservedUsernames))));
        self::assertContains('spam.example', $this->addedLines(Setting::BlockedEmailDomains));
    }

    public function testImportsBuddypressProfilesGroupsAndMessages(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertCommunity($output);
    }

    private function assertCommunity(string $output): void
    {
        self::assertSame([
            "Tent: choice, everyone, required [Dome|It's a tunnel]", 'Cooks: text, members', 'Location: text, everyone', 'Camping since: text, everyone', 'Remarks: textarea, everyone', 'Phone: text, staff',
        ], $this->profileFields());
        self::assertSame(['Tent' => "It's a tunnel", 'Cooks' => 'Pasta, Rice & beans', 'Location' => 'Hamburg', 'Camping since' => '2011-06-01', 'Remarks' => "Hello\n\nthere", 'Phone' => '555-0100'], $this->answers(2));
        // Only friends saw where Nina lives, and everybody would here.
        self::assertSame(['Remarks' => 'Said to all'], $this->answers(12));
        self::assertMatchesRegularExpression('/Profile answers fewer people could see than others of the same field, left behind\s+1\b/', $output);

        self::assertSame(['open', [2, 3], [], []], $this->groupRoles(1));
        self::assertSame(['request', [12], [9, 10], [2]], $this->groupRoles(2));
        self::assertSame(['private', [1], [], [10]], $this->groupRoles(3));
        $group = $this->row('SELECT title, description FROM user_groups WHERE id = ?', [$this->mapped('group', 1)]);
        self::assertSame(["Camper's & friends", 'For **everybody**.'], [$group['title'] ?? '', $group['description'] ?? '']);
        self::assertSame('Ask @Nina.', $this->scalar('SELECT description FROM user_groups WHERE id = ?', [$this->mapped('group', 2)]));
        // Who was thrown out of a group is not in it here.
        self::assertNull($this->scalar('SELECT 1 FROM user_group_members WHERE group_id = ? AND user_id = ?', [$this->mapped('group', 1), $this->mapped('user', 9)]));

        self::assertSame($this->mapped('user', 2), (int) $this->scalar('SELECT inviter_user_id FROM invited_members WHERE user_id = ?', [$this->mapped('user', 12)]));
        self::assertSame([2], $this->others('member_follows', 12));

        $conversation = $this->row('SELECT * FROM conversations') ?? [];
        self::assertSame(['Lake & tent', 'Mira B.', 1], [$conversation['title'] ?? '', $conversation['starter_username'] ?? '', (int) ($conversation['reply_count'] ?? 0)]);
        self::assertSame(["It's **on**?", 'Yes.'], static::$db->column('SELECT message FROM conversation_messages ORDER BY id'));
        self::assertSame([[2, 'active', 1, 0], [3, 'left', 0, 0], [12, 'active', 0, 1]], array_map(static fn (array $row): array => [(int) $row['old_id'], $row['state'], (int) $row['is_unread'], (int) $row['is_starred']], static::$db->select(
            "SELECT m.old_id, p.* FROM conversation_participants p INNER JOIN import_map m ON m.new_id = p.user_id AND m.content_type = 'user' ORDER BY m.old_id",
        )));
        self::assertSame(['Off to the lake with @Jonas'], static::$db->column('SELECT message FROM profile_posts'));
        self::assertMatchesRegularExpression('/Friendships, left behind\s+1\b/', $output);
    }

    public function testImportsForumsWithWhoMayReadAndWrite(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertForums($output);
    }

    private function assertForums(string $output): void
    {
        self::assertSame(['category', 'forum', 'forum', 'category'], [$this->forum(20)['node_type'], $this->forum(21)['node_type'], $this->forum(24)['node_type'], $this->forum(26)['node_type']]);
        self::assertSame(['General & more', 'Everything else', $this->mapped('forum', 20)], [$this->forum(21)['title'], $this->forum(21)['description'], (int) $this->forum(21)['parent_id']]);
        self::assertLessThan((int) $this->forum(21)['display_order'], (int) $this->forum(22)['display_order']);
        // Closed forums, and those below them.
        self::assertSame([1, 0, 0], [(int) $this->forum(21)['allow_posting'], (int) $this->forum(24)['allow_posting'], (int) $this->forum(25)['allow_posting']]);
        self::assertSame(0, $this->mapped('forum', 31));

        // Nina takes part, Lena only looks, Jonas moderates, and Mira is in a public group.
        self::assertSame(['all', 'tr', 'all', '', 'all', 'tr'], [$this->reads('Nina', 21), $this->writes('Nina', 21), $this->reads('Lena', 21), $this->writes('Lena', 21), $this->reads('Jonas', 21), $this->writes('Jonas', 21)]);
        self::assertSame(['all', 'tr', '', ''], [$this->reads('Nina', 22), $this->writes('Nina', 22), $this->reads('Lena', 22), $this->writes('Lena', 22)]);
        self::assertSame(['', '', 'all'], [$this->reads('Nina', 23), $this->reads('Lena', 23), $this->reads('Jonas', 23)]);
        self::assertSame(['all', '', 'all', 'tr', 'all', ''], [$this->reads('Nina', 27), $this->writes('Nina', 27), $this->reads('Mira B.', 27), $this->writes('Mira B.', 27), $this->reads('Lena', 27), $this->writes('Lena', 27)]);
        // A private group's forum, and the one below it, are its members' and the moderators'.
        foreach ([28, 29] as $forum) {
            self::assertSame(['all', 'tr', '', '', 'all'], [$this->reads('Nina', $forum), $this->writes('Nina', $forum), $this->reads('Mira B.', $forum), $this->reads('Lena', $forum), $this->reads('Jonas', $forum)], (string) $forum);
        }
        $guest = $this->newClient();
        $this->page($guest, '/forums/' . $this->mapped('forum', 21))->assertOk();
        $this->page($guest, '/forums/' . $this->mapped('forum', 22))->assertStatus(404);
        self::assertStringContainsString('take them out of the group: Spectators (', $output);
        self::assertStringContainsString('General & more (Mira B.)', $output);
        self::assertStringContainsString("moderators of BuddyPress's groups could moderate", $output);
    }

    public function testImportsTopicsAndReplies(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertTopics($output);
        $this->assertReplies($output);
        // The team reads why something is deleted, and not a name nobody knows.
        $page = $this->page($this->adminClient(), '/threads/' . $this->mapped('thread', 45))->assertOk();
        $page->assertSee('Reason: It was private in the old forum.')->assertDontSee('Deleted by');
    }

    private function assertTopics(string $output): void
    {
        $camp = $this->topic(40);
        self::assertSame(['Where do you camp? & why', 'Mira B.', self::NOW, 1, 0, 'visible', $this->mapped('forum', 21)], [$camp['title'], $camp['username'], (int) $camp['created_at'], (int) $camp['is_sticky'], (int) $camp['is_locked'], $camp['state'], (int) $camp['node_id']]);
        self::assertSame(['lakes'], static::$db->column('SELECT t.name FROM tags t INNER JOIN thread_tags x ON x.tag_id = t.id WHERE x.thread_id = ?', [$camp['id']]));

        // Sticky everywhere: announced in all forums.
        self::assertSame(1, (int) $this->topic(41)['is_sticky']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM thread_announcements WHERE thread_id = ? AND node_id = 0', [$this->mapped('thread', 41)]));
        self::assertSame([1, self::NOW - 100], [(int) $this->topic(42)['is_locked'], (int) $this->topic(42)['created_at']]);
        self::assertSame(['moderated', 'Anna & Tom', 0], [$this->topic(43)['state'], $this->topic(43)['username'], (int) $this->topic(43)['user_id']]);
        self::assertSame(['deleted', 1, self::NOW + 500], [$this->topic(44)['state'], (int) $this->topic(44)['is_locked'], (int) $this->scalar("SELECT deleted_at FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$this->mapped('thread', 44)])]);
        self::assertSame(['deleted', 'It was private in the old forum.'], [$this->topic(45)['state'], $this->scalar("SELECT reason FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$this->mapped('thread', 45)])]);
        self::assertMatchesRegularExpression('/Private threads, which only the team sees now \(they are deleted here\)\s+1\b/', $output);
        self::assertSame('Topics without a forum', $this->scalar('SELECT title FROM nodes WHERE id = ?', [$this->topic(47)['node_id']]));
        self::assertSame([0, 0], [$this->mapped('thread', 48), $this->mapped('thread', 49)]);
        self::assertMatchesRegularExpression('/Topics and replies marked as spam, left behind\s+2\b/', $output);
        self::assertSame('Olga', $this->topic(52)['username']);

        $planned = $this->row('SELECT * FROM scheduled_threads') ?? [];
        self::assertSame(['New year', 'Happy **2096**!', 3_976_214_400, '["lakes"]'], [$planned['title'] ?? '', $planned['message'] ?? '', (int) ($planned['publish_at'] ?? 0), $planned['tags'] ?? '']);
        self::assertSame(['packing-list.txt'], static::$db->column('SELECT filename FROM attachments WHERE content_id = 0 AND temp_key = ?', [$planned['attachment_key'] ?? '']));
    }

    private function assertReplies(string $output): void
    {
        $opener = $this->post(40);
        $files = static::$db->column("SELECT filename FROM attachments WHERE content_type = 'post' AND content_id = ? ORDER BY id", [$opener['id']]);
        self::assertSame(['tent.jpg', 'packing-list.txt', 'lake-150x150.jpg'], $files);
        [$tent, , $lake] = array_map(intval(...), static::$db->column("SELECT id FROM attachments WHERE content_type = 'post' AND content_id = ? ORDER BY id", [$opener['id']]));
        self::assertSame("We were at the lake 🙂\n\n[attach={$tent}]\n[attach={$lake}]\n@Jonas knows `<b>` & **more**.", $opener['message']);
        self::assertSame(['203.0.113.7', 0, 2, self::NOW + 120, $this->mapped('user', 3)], [$opener['ip'], (int) $opener['position'], (int) $opener['edit_count'], (int) $opener['last_edit_at'], (int) $opener['last_edit_user_id']]);
        self::assertMatchesRegularExpression('/Attachment files missing\s+1\b/', $output);

        // A topic merged into this one is older, and still comes after its first post.
        self::assertSame([1, self::NOW + 1], [(int) $this->post(39)['position'], (int) $this->post(39)['created_at']]);
        self::assertSame("[quote=\"Mira B.\" post={$opener['id']}]\nat the lake\n[/quote]\n\nWhich one, @\"Mira B.\"?", $this->post(60)['message']);
        self::assertSame(['Anna', 0], [$this->post(61)['username'], (int) $this->post(61)['user_id']]);
        self::assertSame(['deleted', 'moderated', 'deleted'], [$this->post(62)['state'], $this->post(63)['state'], $this->post(64)['state']]);
        self::assertSame(0, $this->mapped('post', 65));
        // What went to the trash with its topic comes back with it; what was there before does not.
        self::assertSame(['visible', 'deleted'], [$this->post(66)['state'], $this->post(67)['state']]);

        self::assertSame([['We wer at the lake', 'Mira B.', self::NOW + 10, self::NOW + 60], ['We were at *the* lake', 'Mira B.', self::NOW + 60, self::NOW + 120]], array_map(
            static fn (array $row): array => [$row['message'], $row['username'], (int) $row['created_at'], (int) $row['replaced_at']],
            static::$db->select('SELECT * FROM post_revisions WHERE post_id = ? ORDER BY id', [$opener['id']]),
        ));
        self::assertSame([[40, 3], [60, 2]], array_map(static fn (array $row): array => [(int) $row['post'], (int) $row['member']], static::$db->select(
            "SELECT p.old_id AS post, u.old_id AS member FROM post_reactions r INNER JOIN import_map p ON p.new_id = r.post_id AND p.content_type = 'post' INNER JOIN import_map u ON u.new_id = r.user_id AND u.content_type = 'user' ORDER BY p.old_id",
        )));
    }

    /** @return list<array{int, bool}> who watches a thread or forum, and whether with e-mails */
    private function watchers(string $table, int $id): array
    {
        $column = $table === 'thread_watches' ? 'thread_id' : 'node_id';
        return array_map(static fn (array $row): array => [(int) $row['old_id'], (bool) $row['notify_email']], static::$db->select(
            "SELECT m.old_id, w.notify_email FROM {$table} w INNER JOIN import_map m ON m.new_id = w.user_id AND m.content_type = 'user' WHERE w.{$column} = ? ORDER BY m.old_id",
            [$id],
        ));
    }

    public function testImportsSubscriptionsAndFavourites(): void
    {
        $this->fixture->later();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        // Jonas wanted no e-mails about topics.
        self::assertSame([[1, true], [3, false]], $this->watchers('thread_watches', $this->mapped('thread', 40)));
        self::assertSame([[2, true]], $this->watchers('node_watches', $this->mapped('forum', 21)));
        self::assertSame([$this->mapped('post', 40)], array_map(intval(...), static::$db->column('SELECT post_id FROM bookmarks WHERE user_id = ?', [$this->mapped('user', 12)])));
        // What an old list said before bbPress 2.6 is not true any more.
        self::assertSame([], $this->watchers('thread_watches', $this->mapped('thread', 41)));
        self::assertSame(['lakes'], static::$db->column('SELECT t.name FROM tag_watches w INNER JOIN tags t ON t.id = w.tag_id WHERE w.user_id = ?', [$this->mapped('user', 3)]));
    }

    public function testReadsWhatOlderVersionsAndOtherSettingsKeep(): void
    {
        $db = $this->fixture->connection();
        $this->fixture->option($db, '_bbp_db_version', 250);
        $this->fixture->userMeta($db, 12, 'wp__bbp_forum_subscriptions', '21');
        $this->fixture->userMeta($db, 12, 'wp__bbp_favorites', '40, 42');
        // Everybody with an account counted as a participant, and roles were not kept.
        $this->fixture->option($db, '_bbp_allow_global_access', '');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(['Shopper', ''], [$this->member(6)['username'], $this->member(2)['website']]);
        self::assertSame([[], [[12, true]], [[12, true]]], [$this->watchers('thread_watches', $this->mapped('thread', 40)), $this->watchers('thread_watches', $this->mapped('thread', 41)), $this->watchers('node_watches', $this->mapped('forum', 21))]);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM bookmarks WHERE user_id = ?', [$this->mapped('user', 12)]));
    }

    public function testReadsSubscriptionsKeptAsTerms(): void
    {
        $db = $this->fixture->connection();
        $this->fixture->option($db, '_bbp_engagements_strategy', 'term');
        $db->execute("INSERT INTO wp_terms VALUES (90, '_bbp_subscription_user_id_12', '_bbp_subscription_user_id_12'), (91, '_bbp_favorite_user_id_2', '_bbp_favorite_user_id_2')");
        $db->execute("INSERT INTO wp_term_taxonomy VALUES (90, 90, '_bbp_subscription_post'), (91, 91, '_bbp_favorite_post')");
        $db->execute('INSERT INTO wp_term_relationships VALUES (41, 90), (24, 90), (41, 91)');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame([[[12, true]], []], [$this->watchers('thread_watches', $this->mapped('thread', 41)), $this->watchers('thread_watches', $this->mapped('thread', 40))]);
        self::assertSame([[12, true]], $this->watchers('node_watches', $this->mapped('forum', 24)));
        self::assertSame([$this->mapped('user', 2)], array_map(intval(...), static::$db->column('SELECT user_id FROM bookmarks')));
    }

    public function testNothingIsWatchedWhereSubscriptionsWereOff(): void
    {
        $db = $this->fixture->connection();
        $this->fixture->option($db, '_bbp_enable_subscriptions', '0');
        $this->fixture->option($db, '_bbp_enable_favorites', '');
        $this->import();
        self::assertSame([0, 0, 0], [(int) $this->scalar('SELECT COUNT(*) FROM thread_watches'), (int) $this->scalar('SELECT COUNT(*) FROM node_watches'), (int) $this->scalar('SELECT COUNT(*) FROM bookmarks')]);
    }

    public function testMembersWithoutARoleMayOnlyRead(): void
    {
        $db = $this->fixture->connection();
        // bbPress 2.7 can leave them without one; before, the administrators could choose what everybody new is.
        $this->fixture->option($db, '_bbp_allow_global_access', '2');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(['all', '', '', 'all', 'tr'], [$this->reads('Tara', 21), $this->writes('Tara', 21), $this->reads('Tara', 22), $this->reads('Nina', 22), $this->writes('Nina', 22)]);
        self::assertSame('all', $this->readsExtraForum('Tara'));
    }

    private function readsExtraForum(string $username): string
    {
        $forum = $this->mapped('forum-extra', 1);
        $rights = $this->app()->container->get(\Inferno\Permission\PermissionService::class)->load((int) $this->scalar('SELECT permission_combination_id FROM users WHERE username = ?', [$username]));
        return $rights->has(\Inferno\Permission\Permission::ViewThreads, $forum) ? ($rights->has(\Inferno\Permission\Permission::PostReply, $forum) ? 'writes' : 'all') : '';
    }

    public function testForumsOnlySomePeopleGotIntoStayClosed(): void
    {
        $db = $this->fixture->connection();
        $this->fixture->option($db, 'active_plugins', ['bbpress/bbpress.php', 'members/members.php', 'bbp-private-groups/bbp-private-groups.php', 'paid-memberships-pro/paid-memberships-pro.php']);
        // A role of the plugin Members, a password, a paid membership, and groups of Private Groups with rights of their own.
        $this->fixture->postMeta($db, 24, '_members_access_role', 'vip');
        $db->execute("UPDATE wp_posts SET post_password = 'open sesame' WHERE ID = 27");
        $db->execute('CREATE TABLE wp_pmpro_memberships_pages (membership_id INTEGER, page_id INTEGER)');
        $db->execute('INSERT INTO wp_pmpro_memberships_pages VALUES (1, 22)');
        $this->fixture->option($db, 'rpg_groups', ['group1' => 'Scouts &amp; co', 'group2' => 'Guides', 'group3' => 'Hermits']);
        $this->fixture->option($db, 'rpg_topic_permissions', ['activate' => '1']);
        foreach (['group1', 'group2', 'group3', 'group9'] as $group) {
            $this->fixture->postMeta($db, 21, '_private_group', $group);
        }
        $this->fixture->postMeta($db, 21, '_private_group_group2', '1');
        $this->fixture->postMeta($db, 21, '_private_group_group3', '5');
        $this->fixture->userMeta($db, 2, 'private_group', 'group1');
        $this->fixture->userMeta($db, 12, 'private_group', '*group2*');
        $this->fixture->userMeta($db, 10, 'private_group', '*group3*group9*');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);

        foreach ([22, 24, 25, 27] as $forum) {
            self::assertSame(['', 'all'], [$this->reads('Nina', $forum), $this->reads('Jonas', $forum)], (string) $forum);
        }
        self::assertStringContainsString('Here only the team sees them until you say who else may: Members, Archive, Campers.', $output);
        self::assertStringContainsString('The website used Members, Paid Memberships Pro, which', $output);
        self::assertSame(['all', 'tr', 'all', '', 'own', 'tr', ''], [
            $this->reads('Mira B.', 21), $this->writes('Mira B.', 21), $this->reads('Nina', 21), $this->writes('Nina', 21), $this->reads('Tara', 21), $this->writes('Tara', 21), $this->reads('paul', 21),
        ]);
        self::assertSame('Scouts & co', $this->scalar('SELECT title FROM user_groups WHERE id = ?', [$this->mapped('group', 1_000_000_001)]));
        self::assertSame('internal', $this->groupRoles(1_000_000_001)[0]);
        // Jonas, in none of the groups, moderates them all.
        self::assertSame('all', $this->reads('Jonas', 21));
        self::assertStringNotContainsString('kept some moderators out', $output);
    }

    public function testMembersOfSeveralKindsGetNoMoreThanBefore(): void
    {
        $db = $this->fixture->connection();
        $this->fixture->option($db, 'active_plugins', ['bbpress/bbpress.php', 'bbp-private-groups/bbp-private-groups.php']);
        $this->fixture->option($db, 'rpg_groups', ['group1' => 'Scouts', 'group2' => 'Guides']);
        $this->fixture->postMeta($db, 21, '_private_group', 'group1');
        // Lena only looks on, in every group she is in; and Jonas moderates, but is let into the forums of Guides alone.
        $this->fixture->userMeta($db, 4, 'private_group', 'group1');
        $db->execute("INSERT INTO wp_bp_groups_members (group_id, user_id, comments) VALUES (1, 4, ''), (2, 4, '')");
        $this->fixture->userMeta($db, 3, 'private_group', 'group2');
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        foreach ([21, 27, 28] as $forum) {
            self::assertSame(['all', ''], [$this->reads('Lena', $forum), $this->writes('Lena', $forum)], (string) $forum);
        }
        self::assertSame(['', 'all'], [$this->reads('Jonas', 21), $this->reads('Jonas', 22)]);
        self::assertStringContainsString('kept some moderators out of some forums', $output);
    }

    public function testWithoutBuddypressItsTablesSayNothing(): void
    {
        $db = $this->fixture->connection();
        $db->execute("DELETE FROM wp_sitemeta WHERE meta_key = 'active_sitewide_plugins'");
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame([0, 0, 0], [$this->mapped('group', 1), (int) $this->scalar('SELECT COUNT(*) FROM conversations'), (int) $this->scalar('SELECT COUNT(*) FROM profile_fields')]);
        // Its groups are gone, so nobody but the team gets into the forum of a private one.
        self::assertSame(['', 'all', 'tr'], [$this->reads('Nina', 28), $this->reads('Jonas', 28), $this->writes('Nina', 27)]);
    }

    public function testPartsOfBuddypressNobodySawStayBehind(): void
    {
        $this->fixture->option($this->fixture->connection(), 'bp-active-components', ['groups' => '1', 'activity' => '1']);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame([0, 0, 1], [(int) $this->scalar('SELECT COUNT(*) FROM conversations'), (int) $this->scalar('SELECT COUNT(*) FROM profile_fields'), (int) $this->scalar('SELECT COUNT(*) FROM profile_posts')]);
        self::assertSame(['open', [2, 3], [], []], $this->groupRoles(1));
        self::assertStringNotContainsString('Friendships', $output);
    }

    public function testImportsOneWebsiteOfANetwork(): void
    {
        $this->fixture->remove();
        $this->fixture = BbpressFixture::create('wp_2_');
        $this->prepare($this->app());
        [$code, $output] = $this->import(['--prefix=wp_2_']);
        self::assertSame(0, $code, $output);
        $this->assertMembers($output);
        $this->assertForums($output);
        $this->assertTopics($output);
        $this->assertReplies($output);
        $this->assertCommunity($output);
    }

    public function testImportsFromMariadb(): void
    {
        if (TestDatabase::engine() !== 'mysql') {
            self::markTestSkipped('The import from MariaDB runs with INFERNO_TEST_DB=mysql.');
        }
        // WordPress's tables beside the board's, written outside the test's transaction for the import to see them.
        $credentials = TestDatabase::credentials();
        $wordpress = Connection::fromConfig(['driver' => 'mysql', ...$credentials]);
        try {
            $this->fixture->write($wordpress);
            $this->fixture->later($wordpress);
            $this->source = ['--db=mysql', "--db-host={$credentials['host']}", "--db-port={$credentials['port']}", "--db-name={$credentials['database']}", "--db-user={$credentials['username']}", "--db-pass={$credentials['password']}"];
            [$code, $output] = $this->import();
            self::assertSame(0, $code, $output);
            $this->assertMembers($output);
            $this->assertCommunity($output);
            $this->assertForums($output);
            $this->assertTopics($output);
            $this->assertReplies($output);
        } finally {
            $this->fixture->drop($wordpress);
        }
    }

    public function testAnImportThatGoesOnAddsNothingTwice(): void
    {
        $this->import();
        $counts = fn (): array => array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), [
            'users', 'user_groups', 'nodes', 'threads', 'posts', 'attachments', 'conversations', 'conversation_messages', 'profile_posts', 'post_revisions', 'scheduled_threads', 'thread_watches', 'bookmarks', 'post_reactions', 'import_names', 'profile_fields',
            'group_requests', 'deletion_log',
        ]);
        $before = $counts();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame($before, $counts());
    }

    public function testOldAddressesLeadOn(): void
    {
        $this->import();
        $thread = '/threads/' . $this->mapped('thread', 40);
        $trip = '/threads/' . $this->mapped('thread', 50);
        foreach ([
            '/forums/topic/where-do-you-camp-amp-why/' => $thread, '/forums/topic/where-do-you-camp-amp-why/page/2/' => $thread, '/blog/forums/topic/Where-do-you-camp-amp-why' => $thread, '/old/website/forums/topic/where-do-you-camp-amp-why/' => $thread,
            '/groups/campers/forum/topic/next-trip/' => $trip, '/forums/topic/next-trip/' => $trip,
            '/forums/forum/community/general-amp-more/' => '/forums/' . $this->mapped('forum', 21), '/forums/forum/archive/old-news/page/3/' => '/forums/' . $this->mapped('forum', 25), '/groups/campers/forum/' => '/forums/' . $this->mapped('forum', 27),
            '/forums/users/mira-b/' => '/members/' . $this->mapped('user', 2), '/forums/users/mira-b/topics/page/2/' => '/members/' . $this->mapped('user', 2), '/people/mira-b/profile/' => '/members/' . $this->mapped('user', 2),
            '/forums/reply/60/' => '/posts/' . $this->mapped('post', 60), '/forums/topic-tag/lakes/' => '/tags/' . $this->scalar("SELECT id FROM tags WHERE name = 'lakes'"),
            '/groups/campers/' => '/groups/' . $this->mapped('group', 1), '/groups/campers/members/' => '/groups/' . $this->mapped('group', 1),
        ] as $old => $new) {
            $location = $this->client->get($old)->assertStatus(301)->location();
            // One that looks like another forum's leads to the same without a slash at its end first.
            $location = str_ends_with($location, rtrim($old, '/')) ? $this->client->get(rtrim($old, '/'))->assertStatus(301)->location() : $location;
            self::assertMatchesRegularExpression('~' . preg_quote($new, '~') . '(?:/|\?|$)~', $location, $old);
        }
        // Only what somebody may see says where it went; and nothing else is an address.
        foreach (['/forums/topic/between-us/', '/forums/topic/north-face/', '/groups/surprise/', '/forums/topic/never-was/', '/forums/reply/9999/', '/forums/reply/', '/forums/topic/'] as $hidden) {
            $this->page($this->client, $hidden)->assertStatus(404);
        }
        $this->client->post('/forums/topic/where-do-you-camp-amp-why/', [])->assertStatus(404);
    }

    public function testRenamedAddressesLeadOn(): void
    {
        $db = $this->fixture->connection();
        foreach (['_bbp_include_root' => '', '_bbp_topic_slug' => 'thema', '_bbp_forum_slug' => 'foren', '_bbp_user_slug' => 'leute'] as $name => $value) {
            $this->fixture->option($db, $name, $value);
        }
        $long = str_repeat('a-very-long-title-', 10);
        $this->fixture->post($db, 90, 'topic', 'One', 'Text', 2, self::NOW, ['post_parent' => 21, 'post_name' => $long . 'one']);
        $this->fixture->post($db, 91, 'topic', 'Two', 'Text', 2, self::NOW, ['post_parent' => 21, 'post_name' => $long . 'two']);
        $this->fixture->post($db, 92, 'topic', 'Zelte', 'Text', 2, self::NOW, ['post_parent' => 21, 'post_name' => strtolower(rawurlencode('палатки'))]);
        $this->import();
        foreach (["/thema/{$long}one" => 90, "/thema/{$long}two" => 91, '/thema/' . rawurlencode('палатки') . '/' => 92, '/thema/welcome' => 41] as $old => $topic) {
            self::assertStringContainsString('/threads/' . $this->mapped('thread', $topic), $this->client->get($old)->assertStatus(301)->location(), $old);
        }
        $this->client->get('/foren/community/')->assertStatus(301);
        $this->client->get('/leute/jonas')->assertStatus(301);
    }

    public function testFilesStayBehindWithoutTheWebsitesDirectory(): void
    {
        [$code, $output] = $this->importWithoutPath();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString("Files and images of posts were not imported: give WordPress's directory (--path)", $output);
        self::assertStringContainsString("Avatars were not imported: give WordPress's directory (--path)", $output);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
        self::assertStringContainsString('![Our tent](https://camp.example/wp-content/uploads/2023/11/tent-300x200.jpg)', $this->post(40)['message']);
    }

    /** @return array{int, string} */
    private function importWithoutPath(): array
    {
        return $this->import(['--path=']);
    }

    public function testSaysWhatKeepsItFromStarting(): void
    {
        $db = $this->fixture->connection();
        $this->fixture->option($db, '_bbp_db_version', 210);
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('from before bbPress 2.2', $output);

        $db->execute("DELETE FROM wp_options WHERE option_name = '_bbp_db_version'");
        self::assertStringContainsString('This WordPress has no bbPress. In a network of websites, give the prefix of the one with the forums (such as wp_2_).', $this->import()[1]);
        self::assertStringContainsString('is the table prefix "old_" right?', $this->import(['--prefix=old_'])[1]);
        $db->execute('ALTER TABLE wp_users RENAME TO wp_people');
        self::assertStringContainsString('there is no table wp_users', $this->import()[1]);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM import_map'));
    }
}
