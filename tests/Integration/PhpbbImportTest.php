<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Settings\Setting;
use Inferno\Tests\Support\PhpbbFixture;
use Inferno\User\SystemGroup;
use Override;

final class PhpbbImportTest extends ImportTestCase
{
    private PhpbbFixture $fixture;

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = PhpbbFixture::create();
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
        $this->fixture->addSmilies();
        $this->fixture->addProfiles();
        $this->fixture->addModeration();
        $this->fixture->addIdeas();
        $db = $this->fixture->connection();
        $db->update('phpbb_users', ['user_allow_pm' => 0, 'user_allow_viewonline' => 0], ['user_id' => 8]);
        $db->update('phpbb_forums', ['forum_status' => 1], ['forum_id' => 5]);
        // Replies to applications wait for approval, too.
        $db->insert('phpbb_acl_roles_data', ['role_id' => 18, 'auth_option_id' => 8, 'auth_setting' => 1], idColumn: null);
        $db->update('phpbb_topics', ['poll_max_options' => 2, 'poll_length' => 300_000_000], ['topic_id' => 1]);
    }

    #[Override]
    protected function source(): string
    {
        return 'phpbb';
    }

    #[Override]
    protected function fixtureDirectory(): string
    {
        return $this->fixture->directory;
    }

    #[Override]
    protected function fixtureDatabase(): string
    {
        return $this->fixture->directory . '/phpbb.sqlite';
    }

    public function testImportsMembersWithTheirPasswordsGroupsAndProfiles(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Import complete.', $output);

        // The anonymous user and bots are not members.
        self::assertSame(0, $this->mapped('user', 1));
        self::assertSame(0, $this->mapped('user', 6));

        // The founder's name was taken by the board's administrator.
        $founder = $this->member(2);
        self::assertSame('Admin 2', $founder['username']);
        self::assertSame(SystemGroup::Administrator->value, (int) $founder['primary_group_id']);
        self::assertStringContainsString('"Admin" is now "Admin 2"', $output);

        // The administrator's own old account is their account here.
        self::assertSame(1, $this->mapped('user', 9));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM users WHERE email = 'admin@example.test'"));

        $mira = $this->member(3);
        self::assertSame('mira@old.example', $mira['email']);
        self::assertSame('de', $mira['locale']);
        self::assertSame('https://mira.example', $mira['website']);
        self::assertSame('Hamburg', $mira['location']);
        self::assertSame('*Cheers, Mira*', $mira['signature']);
        self::assertSame(1, (int) $mira['avatar_version']);
        self::assertFileExists($this->fixture->directory . '/target/public/data/avatars/0/' . $mira['id'] . '-lg.webp');
        $team = (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Team & Friends'");
        self::assertGreaterThan(0, $team);
        // Its members' names were dark green, and are green here.
        self::assertSame('green', $this->scalar('SELECT style FROM user_groups WHERE id = ?', [$team]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$mira['id'], $team]));

        // A membership still waiting for approval is not one.
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$this->mapped('user', 5), $team]));
        self::assertSame(SystemGroup::Moderator->value, (int) $this->member(4)['primary_group_id']);
        self::assertSame('email_pending', $this->member(7)['state']);

        // Two members with one address: the second keeps a placeholder until an administrator sets one.
        self::assertSame('member-8@import.invalid', $this->member(8)['email']);
        // A hash the board cannot check: the member sets a new password.
        self::assertSame('', $this->member(5)['password_hash']);
        self::assertMatchesRegularExpression('/Members who must set a new password\s+1/', $output);

        // Google accounts go on working once an administrator has set Google up. What phpBB extensions store may be a name others can take.
        self::assertSame([[3, 'Google', '110248495921238986420'], [5, 'Google', '110248495921238986421']], array_map(static fn (array $account): array => array_slice($account, 0, 3), $this->signInAccounts()));
        self::assertSame([['Google', 'oidc', 'https://accounts.google.com']], $this->providersToSetUp());
        self::assertStringContainsString('Members keep the accounts they signed in with: Google (2).', $output);
        self::assertStringContainsString('Members also signed in with facebook (1), github (1); these connections could not come over.', $output);
        // Whoever used the administrator's address in the old forum must not get into the administrator's account with theirs.
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM user_identities WHERE user_id = 1 OR subject = '666'"));
        self::assertMatchesRegularExpression('/Accounts at other services that could not be connected\s+1/', $output);

        // Old passwords keep working and are replaced by the board's own hash on sign-in.
        $this->newClient()->login('Mira', 'Mira-pass-1234')->assertRedirect('/');
        self::assertStringStartsWith('$argon2id$', $this->member(3)['password_hash']);
        $this->newClient()->login('Jonas', 'test12345')->assertRedirect('/');
        self::assertStringStartsWith('$argon2id$', $this->member(4)['password_hash']);
        $this->newClient()->login('Admin 2', 'Founder-pass-123')->assertRedirect('/');
        $this->newClient()->login('Jonas', 'wrong-password')->assertRedirect('/login');
    }

    public function testImportsHowMembersGetIntoGroupsWhoLeadsThemAndWhoWaits(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        // On request, by invitation, seen by its members alone, open to everyone.
        self::assertSame(['request', [3], [5, 8], []], $this->groupRoles(8));
        self::assertSame([['invite', [], [], []], ['private', [], [], []], ['open', [], [], []]], array_map($this->groupRoles(...), [9, 10, 11]));
        // Administrators alone decide about a group whose members moderated, so it has no leaders and no requests here; nor have the board's own.
        self::assertSame(['internal', [], [], []], $this->groupRoles(12));
        self::assertSame(['internal', [], [], []], $this->groupRoles(5));
        self::assertStringContainsString('Members of "Event helpers" had moderator permissions in phpBB', $output);
        self::assertStringNotContainsString('Members of "Photo club"', $output);
        self::assertStringContainsString('2 requests to join a group had no answer yet', $output);

        $team = $this->mapped('group', 8);
        self::assertSame('For **friends** & helpers.', $this->scalar('SELECT description FROM user_groups WHERE id = ?', [$team]));
        $this->client->get('/groups')->assertOk()->assertSee('Team &amp; Friends')->assertSee('Photo club')->assertSee('Jury')
            ->assertDontSee('Secret circle')->assertDontSee('Event helpers');
        $this->client->get('/memberlist.php?mode=group&g=8')->assertStatus(301)->assertHeader('Location', "/groups/{$team}/team-friends");
        $this->client->get("/groups/{$team}/team-friends")->assertOk()->assertSee('For <strong>friends</strong> &amp; helpers.');
        foreach ([10, 12, 5, 99] as $group) {
            $this->client->get('/memberlist.php?mode=group&g=' . $group)->assertStatus(404);
        }

        // Mira leads the group on, and sees the one only its members do. Lena is banned: her request waits until she may join.
        $mira = $this->newClient();
        $mira->login('Mira', 'Mira-pass-1234')->assertRedirect('/');
        $mira->get('/memberlist.php?mode=group&g=10')->assertStatus(301);
        $mira->get("/groups/{$team}/team-friends")->assertOk()->assertSee('Twin')->assertDontSee('Lena');
        $twin = $this->mapped('user', 8);
        $mira->post("/groups/{$team}/requests/{$twin}/accept")->assertRedirect("/groups/{$team}/team-friends");
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$twin, $team]));
        self::assertSame(['request', [3], [5], []], $this->groupRoles(8));
    }

    public function testImportsForumsAndWhoMaySeeThem(): void
    {
        self::assertSame(0, $this->import()[0]);

        // The installer's forums made way for the imported ones.
        self::assertSame(6, (int) $this->scalar('SELECT COUNT(*) FROM nodes'));
        $category = $this->node($this->mapped('forum', 1));
        self::assertSame(['category', 'Main & More', 0], [$category['node_type'], $category['title'], (int) $category['parent_id']]);
        $general = $this->node($this->mapped('forum', 2));
        self::assertSame(['forum', 'General', 'Talk about <anything>'], [$general['node_type'], $general['title'], $general['description']]);
        self::assertSame((int) $category['id'], (int) $general['parent_id']);
        // The forum's rules come along, with the address phpBB linked them at; members need not accept them here.
        self::assertSame(["**No spam**, please.\n\n<https://example.test/rules>", 1, 0], [$general['rules'], (int) $general['rules_version'], (int) $general['rules_ack']]);
        self::assertStringContainsString('<strong>No spam</strong>', (string) $general['rules_html']);
        $shop = $this->node($this->mapped('forum', 4));
        self::assertSame(['link', 'https://shop.example'], [$shop['node_type'], $shop['link_url']]);

        $staff = $this->mapped('forum', 3);
        $this->page($this->client, '/forums/' . $general['id'])->assertOk()->assertSee('Welcome &amp; hello!');
        $this->page($this->client, '/forums/' . $staff)->assertStatus(404);
        $this->client->get('/')->assertSee('General')->assertDontSee('Staff room');

        $member = $this->newClient();
        $member->login('Mira', 'Mira-pass-1234')->assertRedirect('/');
        $this->page($member, '/forums/' . $staff)->assertStatus(404);
        $this->page($member, '/threads/' . $this->mapped('thread', 5))->assertStatus(404);

        $moderator = $this->newClient();
        $moderator->login('Jonas', 'test12345')->assertRedirect('/');
        $this->page($moderator, '/forums/' . $staff)->assertOk()->assertSee('Staff only');
        $this->page($moderator, '/threads/' . $this->mapped('thread', 5))->assertOk()->assertSee('Secret team plans');
        $this->page($this->adminClient(), '/forums/' . $staff)->assertOk();
    }

    public function testImportsProfileFieldsAndFoes(): void
    {
        $this->fixture->addProfiles();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        // In the old board's language; phpBB's own only where somebody used them, and none of a service that is gone.
        self::assertSame([
            'Interests: textarea, everyone', 'X (Twitter): url, everyone, in posts', 'Zelt & Tarp: choice, everyone, required, in posts [Keins|Kuppel|Tunnel & Tarp]',
            'Vegetarian: choice, everyone [No|Yes]', 'Dabei seit: text, everyone', 'Notizen: textarea, staff', 'Kinder: text, staff', 'Laden: url, everyone',
        ], $this->profileFields());
        self::assertSame([
            'Interests' => 'Tents & stars', 'X (Twitter)' => 'https://x.com/mira_x', 'Zelt & Tarp' => 'Tunnel & Tarp', 'Vegetarian' => 'Yes',
            'Dabei seit' => '1999-11-07', 'Notizen' => "Left\nhanded", 'Kinder' => '2', 'Laden' => 'https://mira.example/shop',
        ], $this->answers(3));
        // "None", boxes left empty and no date are no answers; what is no address cannot be one here.
        self::assertSame([], $this->answers(4));
        self::assertMatchesRegularExpression('/Profile answers their field cannot hold\s+1/', $output);

        self::assertSame([[5], []], [$this->others('user_ignores', 3), $this->others('member_follows', 3)]);

        $this->page($this->client, '/members/' . $this->mapped('user', 3) . '?tab=about')->assertOk()->assertSee('Tunnel &amp; Tarp')->assertDontSee('handed');
        // An import that goes on makes nothing twice.
        self::assertSame(0, $this->import()[0]);
        self::assertCount(8, $this->profileFields());
    }

    public function testImportsWherePostsCount(): void
    {
        self::assertSame(0, $this->import()[0]);
        // In the last, members' posts did not count, though those of the team and its friends did.
        self::assertSame([true, true, true, false], array_map(fn (int $forum): bool => $this->countsAndSorts($forum)[0], [2, 3, 5, 6]));
    }

    public function testImportsWhatTheTeamKnewAndDecided(): void
    {
        $this->fixture->addModeration();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $until = 'until ' . (PhpbbFixture::NOW - 2000 + 5000 * 86_400);
        self::assertSame([
            ['reason' => 'An old one', 'by' => 'Jonas', 'state' => 'expired'],
            ['reason' => 'Please stay "calm" 😀 The <team>', 'by' => 'Jonas', 'about' => 'Welcome & hello!', 'message' => "Please stay \"calm\" 😀\n\nThe <team>", 'state' => $until],
            ['reason' => '—', 'by' => 'Former member', 'state' => 'until ' . (PhpbbFixture::NOW - 1000 + 5000 * 86_400)],
        ], $this->warningsOf(5));
        self::assertSame(0, (int) $this->member(5)['warning_points']);
        self::assertSame(['Former member: Knows "Mira"'], $this->notesOf(5));
        self::assertSame([
            'post Admin: Welcome & hello!' => ['Mira: The post is an advertisement.'],
            'post Jonas: Welcome & hello!' => ["Former member: Off & on\nLook & see"],
        ], $this->openReports());
        // The post as it was when it was reported, else as it is.
        self::assertSame(['{"message":"Buy **pills**"}', true], [
            self::scalar('SELECT snapshot FROM report_comments ORDER BY id'), str_contains((string) self::scalar('SELECT snapshot FROM report_comments ORDER BY id DESC'), 'Thanks'),
        ]);
        self::assertMatchesRegularExpression('/Open reports of private messages, left out\s+1/', $output);

        self::assertSame([0 => 'Beginner', 50 => 'Tent & pole'], $this->titleLadder());
        self::assertSame([2, 2], [(int) $this->member(3)['reaction_score'], (int) $this->post(1)['reaction_score']]);
        self::assertSame(['impressum' => ['Impressum & mehr', 'Who **we** are', true], 'rules' => ['Rules', 'Be *kind*', true], 'rules-2' => ['Later', 'Not yet', false]], $this->ownPages());
        self::assertSame(['everyone', 'members', 'everyone'], static::$db->column('SELECT audience FROM pages ORDER BY id'));
        $this->client->get('/pages/impressum')->assertOk()->assertSee('Impressum &amp; mehr');
        self::assertSame(['Site Admin', ''], [$this->member(2)['custom_title'], $this->member(3)['custom_title']]);
        self::assertSame(['Boss', 'moderation'], $this->addedLines(Setting::ReservedUsernames));
        self::assertStringContainsString('only the name itself is reserved: *moderation*, a*z.', $output);
        self::assertSame(['spam.example', '*.junk.example', '*.zz'], $this->addedLines(Setting::BlockedEmailDomains));
        self::assertStringContainsString('2 banned e-mail addresses were left out', $output);

        // The team finds them where it looks for them.
        $admin = $this->adminClient();
        $this->page($admin, '/mod/reports')->assertOk()->assertSee('Welcome &amp; hello!');
        $this->page($admin, '/mod/members/' . $this->mapped('user', 5))->assertOk()->assertSee('Knows &quot;Mira&quot;')->assertSee('An old one');

        // An import that goes on makes nothing twice.
        self::assertSame(0, $this->import()[0]);
        self::assertCount(3, $this->warningsOf(5));
        self::assertSame([1, 2, 2], [count($this->notesOf(5)), count($this->openReports()), count($this->titleLadder())]);
        self::assertCount(2, $this->addedLines(Setting::ReservedUsernames));
    }

    public function testImportsOccupationAndInterestsFromPhpbb30(): void
    {
        $db = $this->fixture->connection();
        $db->execute("ALTER TABLE phpbb_users ADD COLUMN user_occ TEXT DEFAULT ''");
        $db->execute("ALTER TABLE phpbb_users ADD COLUMN user_interests TEXT DEFAULT ''");
        $db->update('phpbb_users', ['user_occ' => 'Baker &amp; cook'], ['user_id' => 3]);
        self::assertSame(0, $this->import()[0]);
        self::assertSame([['Occupation: text, everyone'], ['Occupation' => 'Baker & cook']], [$this->profileFields(), $this->answers(3)]);
    }

    public function testImportsWhoMayWriteInEachForum(): void
    {
        self::assertSame(0, $this->import()[0]);
        $this->createMember('Reader');
        // General, News (written by the team), Applications (which wait for approval, except those of the team's friends), the staff room.
        self::assertSame(['tr', '', 't?', ''], array_map(fn (int $forum): string => $this->writes('Reader', $forum), [2, 5, 6, 3]));
        self::assertSame(['tr', '', 'tr', ''], array_map(fn (int $forum): string => $this->writes('Mira', $forum), [2, 5, 6, 3]));
        self::assertSame(['tr', 'tr', 'tr', 'tr'], array_map(fn (int $forum): string => $this->writes('Jonas', $forum), [2, 5, 6, 3]));
        self::assertSame(['tr', 'tr', 'tr', 'tr'], array_map(fn (int $forum): string => $this->writes('Admin', $forum), [2, 5, 6, 3]));

        [$news, $applications] = [$this->mapped('forum', 5), $this->mapped('forum', 6)];
        $reader = $this->newClient();
        $reader->login('Reader', 'Member-password-1')->assertRedirect('/');
        $this->page($reader, '/forums/' . $news)->assertOk();
        $reader->get("/forums/{$news}/post-thread")->assertStatus(403);
        $reader->post("/forums/{$applications}/post-thread", ['title' => 'Let me in', 'message' => 'I would like to help.'])->assertRedirect();
        self::assertSame('moderated', $this->scalar("SELECT state FROM threads WHERE title = 'Let me in'"));
    }

    public function testNobodyMayDoMoreThanBefore(): void
    {
        // Never, for one of Mira's groups to start topics, and for everybody with an account to answer applications.
        foreach ([[8, 2, 4], [2, 6, 8]] as [$group, $forum, $option]) {
            $this->fixture->connection()->insert('phpbb_acl_groups', ['group_id' => $group, 'forum_id' => $forum, 'auth_option_id' => $option, 'auth_role_id' => 0, 'auth_setting' => 0], idColumn: null);
        }
        self::assertSame(0, $this->import()[0]);
        self::assertSame(['r', 'tr', 'tr'], [$this->writes('Mira', 2), $this->writes('Lena', 2), $this->writes('Jonas', 2)]);
        self::assertSame(['t', 'all'], [$this->writes('Mira', 6), $this->reads('Mira', 6)]);
        // Administrators keep their access.
        self::assertSame(['tr', 'tr'], [$this->writes('Admin', 2), $this->writes('Admin', 6)]);
    }

    public function testImportsThreadsAndPostsAsTheBoardsMarkdown(): void
    {
        [, $output] = $this->import();

        // Shadows of moved topics and topics of forums that are gone stay behind.
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM threads WHERE title = 'Welcome & hello!'"));
        self::assertSame(0, $this->mapped('thread', 3));
        self::assertSame(0, $this->mapped('thread', 6));
        self::assertSame(0, $this->mapped('post', 8));

        $thread = $this->thread($this->mapped('thread', 1));
        self::assertSame(42, (int) $thread['view_count']);
        // Four posts are visible: Mira's, Jonas's, the visitor's and the administrator's; one was deleted.
        self::assertSame(3, (int) $thread['reply_count']);
        self::assertSame($this->mapped('user', 3), (int) $thread['user_id']);

        $first = $this->post(1);
        self::assertSame("Welcome to the **new** board 🙂\nSee [our site](https://example.com/a_b):\n[attach=" . $this->mapped('attachment', 1) . ']', $first['message']);
        self::assertStringContainsString('<strong>new</strong>', $first['message_html']);
        self::assertStringContainsString('href="https://example.com/a_b"', $first['message_html']);
        self::assertSame(1, (int) $first['attach_count']);

        $reply = $this->post(2);
        self::assertStringStartsWith('[quote="Mira" post=' . $first['id'] . "]\nWelcome to the new board\n[/quote]", $reply['message']);
        self::assertStringContainsString("```\necho \"[b]not bold[/b]\";\n```", $reply['message']);
        self::assertStringContainsString("- one\n- two", $reply['message']);
        self::assertSame(2, (int) $reply['edit_count']);
        self::assertSame($this->mapped('user', 4), (int) $reply['last_edit_user_id']);
        self::assertSame('192.0.2.2', $reply['ip']);

        // A guest's post keeps the name they gave; what looked like formatting stays text.
        $guest = $this->post(3);
        self::assertSame([0, 'Visitor'], [(int) $guest['user_id'], $guest['username']]);
        self::assertSame('Hello from a visitor with \*stars\* and \[b\]literal\[/b\]', $guest['message']);
        self::assertStringContainsString('*stars* and [b]literal[/b]', $guest['message_html']);

        // phpBB 3.0: BBCode tagged with the post's uid, smilies and links as HTML.
        self::assertSame('**Old bold** text 🙂 and http://old.example.com/x & more', $this->post(4)['message']);

        // Posts and threads phpBB kept as deleted are deleted here, with who did it and why.
        self::assertSame('deleted', $this->post(5)['state']);
        self::assertSame(['Admin 2', 'Rude'], array_values($this->row("SELECT username, reason FROM deletion_log WHERE content_type = 'post' AND content_id = ?", [$this->mapped('post', 5)]) ?? []));
        $spam = $this->thread($this->mapped('thread', 4));
        self::assertSame('deleted', $spam['state']);
        self::assertSame('Spam', $this->scalar("SELECT reason FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$spam['id']]));

        $announcement = $this->thread($this->mapped('thread', 2));
        self::assertSame([1, 1], [(int) $announcement['is_sticky'], (int) $announcement['is_locked']]);
        $global = $this->thread($this->mapped('thread', 7));
        self::assertSame([$this->mapped('forum', 2), 1, 1], [(int) $global['node_id'], (int) $global['is_sticky'], (int) $global['reply_count'] + 1]);
        self::assertStringContainsString('Global announcements of phpBB 3.0 now belong to the first forum and are announced in all forums.', $output);
        // Global announcements show in every forum until their time limit; a sticky past its limit is an ordinary thread.
        $announced = fn (int $old): ?array => $this->row('SELECT node_id, starts_at, ends_at FROM thread_announcements WHERE thread_id = ?', [$this->mapped('thread', $old)]);
        self::assertSame([0, PhpbbFixture::NOW - 80000, 0], array_map(intval(...), array_values($announced(7) ?? [])));
        self::assertSame([0, PhpbbFixture::NOW - 1000, PhpbbFixture::NOW - 1000 + 3000 * 86400], array_map(intval(...), array_values($announced(5) ?? [])));
        self::assertSame(1, (int) $this->thread($this->mapped('thread', 5))['is_sticky']);
        self::assertSame(0, (int) $spam['is_sticky']);
        self::assertNull($announced(2));
        self::assertSame(1, (int) $this->post(9)['user_id']);

        // The picture came over with its downloads; the archive type and the missing file did not.
        $attachment = $this->row('SELECT * FROM attachments WHERE id = ?', [$this->mapped('attachment', 1)]) ?? [];
        self::assertSame(['post', (int) $first['id'], 'photo.png', 7], [$attachment['content_type'], (int) $attachment['content_id'], $attachment['filename'], (int) $attachment['view_count']]);
        self::assertFileExists($this->fixture->directory . '/target/storage/attachments/' . $attachment['storage_key']);
        self::assertFileExists($this->fixture->directory . '/board/files/2_photo0abc', 'The old board is never changed.');
        self::assertSame(0, $this->mapped('attachment', 2));
        self::assertStringContainsString('Attachment "archive.rar" was left out', $output);
        self::assertMatchesRegularExpression('/Attachment files missing\s+1/', $output);

        $this->page($this->client, '/threads/' . $thread['id'])->assertOk()->assertSee('<strong>new</strong>')->assertSee('Visitor');
        // Imported content can be searched (InnoDB adds to its full-text index only on commit; SearchTest covers it).
        if (static::$db->driver() !== 'mysql') {
            $this->client->get('/search?q=visitor')->assertOk()->assertSee('Welcome &amp; hello!');
        }
    }

    public function testImportsPollsConversationsBansWatchesAndBookmarks(): void
    {
        self::assertSame(0, $this->import()[0]);
        $thread = $this->mapped('thread', 1);

        $poll = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$thread]) ?? [];
        self::assertSame(['Favourite colour?', 2, 1], [$poll['question'], (int) $poll['voter_count'], (int) $poll['change_vote']]);
        self::assertSame([['Red', 1], ['Blue', 1]], array_map(
            static fn (array $row): array => [$row['label'], (int) $row['vote_count']],
            static::$db->select('SELECT label, vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$thread]),
        ));
        self::assertSame(1, (int) $this->thread($thread)['has_poll']);

        $conversation = $this->row("SELECT * FROM conversations WHERE title = 'Hello Jonas'") ?? [];
        self::assertSame([1, 2], [(int) $conversation['reply_count'], (int) $conversation['participant_count']]);
        // Its file waited apart from those of the post with the same number.
        // Jonas keeps it in a folder of his own.
        self::assertSame(['Hello Jonas' => 'Old & new friends'], static::$db->pairs(
            'SELECT c.title, f.title FROM conversation_participants p INNER JOIN conversations c ON c.id = p.conversation_id
             INNER JOIN conversation_folders f ON f.id = p.folder_id AND f.user_id = p.user_id WHERE p.user_id = ?',
            [$this->mapped('user', 4)],
        ));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM conversation_folders'));
        $garden = $this->conversationFile((int) $conversation['id']);
        self::assertSame(['garden.png', $this->mapped('user', 4), 1], [$garden['filename'], (int) $garden['user_id'], (int) $garden['view_count']]);
        self::assertSame(['How are you?', '**Fine**, thanks: [attach=' . $garden['id'] . ']'], static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY id', [$conversation['id']]));
        // Mira had not read Jonas's answer yet.
        self::assertSame([1, 0], array_map(fn (int $member): int => (int) $this->scalar(
            'SELECT is_unread FROM conversation_participants WHERE conversation_id = ? AND user_id = ?',
            [$conversation['id'], $this->mapped('user', $member)],
        ), [3, 4]));

        // Bans that are over are not carried over.
        self::assertSame([1, 0], [(int) $this->member(5)['is_banned'], (int) $this->member(7)['is_banned']]);
        self::assertSame('Spam & ads', $this->scalar('SELECT reason FROM bans WHERE user_id = ?', [$this->mapped('user', 5)]));

        self::assertSame(1, (int) $this->scalar('SELECT notify_email FROM thread_watches WHERE user_id = ? AND thread_id = ?', [$this->mapped('user', 4), $thread]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM node_watches WHERE user_id = ? AND node_id = ?', [$this->mapped('user', 3), $this->mapped('forum', 2)]));
        self::assertSame($this->mapped('post', 1), (int) $this->scalar('SELECT post_id FROM bookmarks WHERE user_id = ?', [$this->mapped('user', 5)]));
    }

    public function testSmiliesOfTheBoardsOwnBecomeEmoji(): void
    {
        $this->fixture->addSmilies();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);

        // phpBB's own are emoji the board has; two codes of one picture are one emoji; the name comes from the code, else from the file.
        self::assertSame(
            [['shortcode' => 'camp_fire', 'name' => 'Around the "fire"'], ['shortcode' => 'yes_sir', 'name' => 'Yes']],
            static::$db->select('SELECT shortcode, name FROM custom_emoji ORDER BY shortcode'),
        );
        self::assertSame($this->mapped('emoji', 3), $this->mapped('emoji', 4));
        self::assertStringContainsString('Smilies whose picture is missing', $output);
        self::assertStringContainsString('Smilies whose picture could not be used', $output);

        self::assertSame("Glad to be here :camp_fire::camp_fire: 🙂 :yes_sir: :gone: :drawn: **:camp_fire:**\n\n```\n:camp_fire:\n```", $this->post(9)['message']);
        self::assertSame('Be nice :camp_fire: :yes_sir::gone: and :camp\\_fire: typed', $this->post(10)['message']);
        self::assertSame('All :camp_fire: talk', $this->node($this->mapped('forum', 2))['description']);
        self::assertSame(1, substr_count($this->page($this->newClient(), '/posts/' . $this->mapped('post', 9))->body(), '<strong><img class="emoji"'));

        // An import that goes on knows them again, and brings nothing twice.
        static::$db->execute("DELETE FROM import_map WHERE content_type = 'post' AND old_id = 10");
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM custom_emoji'));
        self::assertStringStartsWith('Be nice :camp_fire: :yes_sir:', $this->post(10)['message']);
    }

    /** phpBB's own extension "Ideas". */
    public function testImportsIdeasAsSuggestionsWithTheirVotes(): void
    {
        $this->fixture->addIdeas();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);

        $forum = $this->mapped('forum', 20);
        self::assertSame(['suggestions', 'votes'], [$this->node($forum)['forum_mode'], $this->node($forum)['default_sort']]);
        self::assertSame('discussions', $this->node($this->mapped('forum', 2))['forum_mode']);
        $first = $this->mapped('thread', 31);
        // Its author's own vote, that of a member who is gone and the one against it do not count.
        $expected = [
            31 => ['suggestion', 'open', 2, 0],
            32 => ['suggestion', 'done', 1, 0],
            33 => ['suggestion', 'duplicate', 1, $first],
            34 => ['suggestion', 'declined', 0, 0],
            35 => ['suggestion', 'in_progress', 0, 0],
        ];
        $actual = [];
        foreach (array_keys($expected) as $topic) {
            $thread = $this->thread($this->mapped('thread', $topic));
            $actual[$topic] = [$thread['thread_type'], $thread['suggestion_status'], (int) $thread['vote_count'], (int) $thread['duplicate_of']];
        }
        self::assertSame($expected, $actual);
        self::assertSame(
            [[$this->mapped('user', 4), PhpbbFixture::NOW - 1000], [$this->mapped('user', 5), PhpbbFixture::NOW - 1000]],
            array_map(static fn (array $row): array => array_map(intval(...), array_values($row)), static::$db->select('SELECT user_id, created_at FROM thread_votes WHERE thread_id = ? ORDER BY user_id', [$first])),
        );
        self::assertStringContainsString('1 votes against ideas were left out: here members vote for suggestions only.', $output);
        self::assertMatchesRegularExpression('/Suggestions\s+5/', $output);

        // Whoever voted there has voted here; the list starts with what is open for votes.
        $jonas = $this->newClient();
        $jonas->login('Jonas', 'test12345')->assertRedirect('/');
        $this->page($jonas, '/forums/' . $forum)->assertOk()->assertSee('A dark theme')->assertSee('Polls')->assertDontSee('Free pizza');
        $jonas->post("/threads/{$first}/vote")->assertRedirect();
        self::assertSame(1, (int) $this->thread($first)['vote_count']);

        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame([5, 4], [(int) $this->scalar("SELECT COUNT(*) FROM threads WHERE thread_type = 'suggestion'"), (int) $this->scalar('SELECT COUNT(*) FROM thread_votes')]);
    }

    public function testOldAddressesLeadToWhatWasImported(): void
    {
        self::assertSame(0, $this->import()[0]);
        $thread = $this->mapped('thread', 1);
        $moved = fn (string $uri): string => $this->client->get($uri)->assertStatus(301)->location();

        self::assertSame("/threads/{$thread}/welcome-hello", $moved('/viewtopic.php?f=2&t=1&start=20'));
        // The old board may have lived in a directory.
        self::assertSame("/threads/{$thread}/welcome-hello", $moved('/forum/viewtopic.php?t=1'));
        self::assertSame('/posts/' . $this->mapped('post', 2), $moved('/viewtopic.php?p=2'));
        self::assertSame('/forums/' . $this->mapped('forum', 2) . '/general', $moved('/viewforum.php?f=2'));
        self::assertSame('/members/' . $this->mapped('user', 3) . '/mira', $moved('/memberlist.php?mode=viewprofile&u=3'));
        self::assertSame('/attachments/' . $this->mapped('attachment', 1), $moved('/download/file.php?id=1'));
        self::assertSame('/', $moved('/index.php?sid=0123456789abcdef'));

        // What the visitor may not see, and what never was, are not found alike.
        foreach (['/viewforum.php?f=3', '/viewtopic.php?t=5', '/viewtopic.php?p=7', '/viewtopic.php?t=4', '/viewtopic.php?t=3', '/viewtopic.php?t=999', '/viewtopic.php', '/memberlist.php?mode=viewprofile&u=1', '/download/file.php?id=2', '/install.php'] as $uri) {
            $this->client->get($uri)->assertStatus(404);
        }
        $moderator = $this->newClient();
        $moderator->login('Jonas', 'test12345')->assertRedirect('/');
        $moderator->get('/viewtopic.php?t=5')->assertStatus(301);
    }

    public function testRunningTheImportAgainContinuesWithoutDuplicates(): void
    {
        self::assertSame(0, $this->import()[0]);
        $tables = ['users', 'user_groups', 'group_leaders', 'group_requests', 'auth_providers', 'user_identities', 'nodes', 'threads', 'posts', 'attachments', 'polls', 'poll_votes', 'conversations', 'conversation_messages', 'bans', 'bookmarks', 'deletion_log'];
        $before = array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables);

        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame($before, array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables));
    }

    public function testRefusesABoardThatAlreadyHasContentAndAWrongPrefix(): void
    {
        [$code, $output] = $this->import(['--prefix=forum_']);
        self::assertSame(1, $code);
        self::assertStringContainsString('These tables are missing (is the table prefix "forum_" right?)', $output);

        $this->startThread($this->adminClient());
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('This board already has threads.', $output);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM import_map'));
    }
}
