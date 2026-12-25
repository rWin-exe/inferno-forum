<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Settings\Setting;
use Inferno\Tests\Support\MybbFixture;
use Inferno\User\SystemGroup;
use Override;

final class MybbImportTest extends ImportTestCase
{
    private MybbFixture $fixture;

    #[Override]
    protected function setUp(): void
    {
        $this->fixture = MybbFixture::create();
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
        $this->fixture->addModeration();
        $this->fixture->addAnnouncements();
        $db = $this->fixture->connection();
        $db->update('mybb_users', ['receivepms' => 0], ['uid' => 7]);
        $db->execute('UPDATE mybb_forumpermissions SET modposts = 1 WHERE gid = 2');
        $db->execute('UPDATE mybb_polls SET timeout = 3650');
    }

    #[Override]
    protected function source(): string
    {
        return 'mybb';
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
        self::assertStringContainsString('Import complete.', $output);

        // The administrator's name was taken by the board's own administrator.
        $founder = $this->member(1);
        self::assertSame('Admin 2', $founder['username']);
        self::assertSame(SystemGroup::Administrator->value, (int) $founder['primary_group_id']);

        // The administrator's own old account is their account here.
        self::assertSame(1, $this->mapped('user', 8));

        $mira = $this->member(2);
        self::assertSame(['mira@old.example', 'de', 'Europe/Berlin'], [$mira['email'], $mira['locale'], $mira['timezone']]);
        self::assertSame(['https://mira.example', 'Hamburg', 'Night owl'], [$mira['website'], $mira['location'], $mira['custom_title']]);
        self::assertSame('*Cheers, Mira* 🙂', $mira['signature']);
        self::assertSame(0, (int) $mira['show_online']);
        self::assertSame(1, (int) $mira['avatar_version']);
        self::assertFileExists($this->fixture->directory . '/target/public/data/avatars/0/' . $mira['id'] . '-lg.webp');
        $team = (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Team & Friends'");
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$mira['id'], $team]));
        // The colour of its members' names, not the background behind them.
        self::assertSame('violet', $this->scalar('SELECT style FROM user_groups WHERE id = ?', [$team]));

        $jonas = $this->member(3);
        self::assertSame([SystemGroup::Moderator->value, 'America/St_Johns'], [(int) $jonas['primary_group_id'], $jonas['timezone']]);
        self::assertSame(['email_pending', 'moderated'], [$this->member(5)['state'], $this->member(6)['state']]);
        self::assertSame('member-7@import.invalid', $this->member(7)['email']);
        self::assertSame('', $this->member(9)['password_hash']);
        self::assertMatchesRegularExpression('/Members who must set a new password\s+1/', $output);

        // A banned member keeps the groups MyBB set aside for the end of the ban.
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$this->mapped('user', 4), $team]));

        // MyBB's "Moderators" group meets the board's own; forum moderators and admin groups are pointed out.
        $moderators = (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Moderators (2)'");
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$this->mapped('user', 11), $moderators]));
        self::assertStringContainsString('Group "Moderators" is now "Moderators (2)"', $output);
        self::assertStringContainsString('Members of "Moderators" were moderators in MyBB', $output);
        self::assertStringContainsString("MyBB's forum moderators were not carried over", $output);

        // Salted MD5 passwords keep working and are replaced by the board's own hash on sign-in.
        $this->newClient()->login('Mira', 'Mira-pass-1234')->assertRedirect('/');
        self::assertStringStartsWith('$argon2id$', $this->member(2)['password_hash']);
        $this->newClient()->login('Jonas', 'test12345')->assertRedirect('/');
        $this->newClient()->login('Admin 2', 'Founder-pass-123')->assertRedirect('/');
        $this->newClient()->login('Jonas', 'wrong-password')->assertRedirect('/login');
    }

    public function testSmiliesOfTheBoardsOwnBecomeEmoji(): void
    {
        $this->fixture->addSmilies();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);

        self::assertSame(
            [['shortcode' => 'camp_fire', 'name' => 'Camp fire'], ['shortcode' => 'yes_sir', 'name' => 'Yes']],
            static::$db->select('SELECT shortcode, name FROM custom_emoji ORDER BY shortcode'),
        );
        // Codes between colons count anywhere, others only on their own; ":D" is none of this board's.
        self::assertSame(
            "Glad to be here :camp_fire::camp_fire: 🙂 :yes_sir: (yes) :gone: :D\n\n```\n:camp_fire:\n```\n\n http://example.com/:camp_fire:",
            $this->post(9)['message'],
        );
        self::assertSame('By the :camp_fire:', $this->member(3)['signature']);
        self::assertStringContainsString('Smilies whose picture is missing', $output);
    }

    public function testImportsForumsAndWhoMaySeeThem(): void
    {
        [, $output] = $this->import();

        self::assertSame(10, (int) $this->scalar('SELECT COUNT(*) FROM nodes'));
        $category = $this->node($this->mapped('forum', 1));
        self::assertSame(['category', 'Main & More'], [$category['node_type'], $category['title']]);
        $general = $this->node($this->mapped('forum', 2));
        self::assertSame(['forum', 'General', 'Talk about <anything>', 1], [$general['node_type'], $general['title'], $general['description'], (int) $general['require_prefix']]);
        // Rules MyBB showed come along with their title; those it did not show stay behind.
        self::assertSame("**House rules**\n\n**No spam**, please.", $general['rules']);
        self::assertSame('', $this->node($this->mapped('forum', 3))['rules']);
        self::assertSame((int) $category['id'], (int) $general['parent_id']);
        self::assertSame(['link', 'https://shop.example'], [$this->node($this->mapped('forum', 5))['node_type'], $this->node($this->mapped('forum', 5))['link_url']]);
        self::assertSame(0, (int) $this->node($this->mapped('forum', 8))['allow_posting']);

        [$staff, $archive, $secret, $support, $hidden] = array_map(fn (int $id): int => $this->mapped('forum', $id), [3, 4, 6, 7, 8]);
        $this->page($this->client, '/forums/' . $general['id'])->assertOk()->assertSee('Welcome &amp; hello!');
        foreach ([$staff, $archive, $secret, $hidden] as $forum) {
            $this->page($this->client, '/forums/' . $forum)->assertStatus(404);
        }
        $this->client->get('/')->assertSee('General')->assertDontSee('Staff room')->assertDontSee('Secret');

        $member = $this->newClient();
        $member->login('Mira', 'Mira-pass-1234')->assertRedirect('/');
        $this->page($member, '/forums/' . $archive)->assertStatus(404);
        $this->page($member, '/threads/' . $this->mapped('thread', 5))->assertStatus(404);
        // Members saw only their own threads in the support forum, and do here too. Mira reads all of them:
        // her other group could read it without that limit, in MyBB as here.
        $this->page($member, '/threads/' . $this->mapped('thread', 7))->assertOk();
        $registered = $this->newClient();
        $registered->login('Twin', 'Twin-pass-12345')->assertRedirect('/');
        $this->page($registered, '/forums/' . $support)->assertOk()->assertSee('Here you see the threads you started');
        $this->page($registered, '/threads/' . $this->mapped('thread', 7))->assertStatus(404);
        self::assertStringNotContainsString('could see only their own threads', $output);
        self::assertStringContainsString('open only to administrators until you allow others: Secret, Hidden', $output);

        $moderator = $this->newClient();
        $moderator->login('Jonas', 'test12345')->assertRedirect('/');
        $this->page($moderator, '/forums/' . $archive)->assertOk();
        $this->page($moderator, '/threads/' . $this->mapped('thread', 5))->assertOk()->assertSee('Secret team plans');
        $this->page($moderator, '/forums/' . $secret)->assertStatus(404);
        $admin = $this->adminClient();
        $this->page($admin, '/forums/' . $secret)->assertOk();
        $this->page($admin, '/forums/' . $hidden)->assertOk();
    }

    public function testImportsProfileFieldsBirthdaysAndIgnoredMembers(): void
    {
        [, $output] = $this->import();
        // "Location" and "Bio" are parts of every profile here.
        self::assertSame(['Hamburg', 'Night owl from the north'], [$this->member(2)['location'], $this->member(2)['about']]);
        self::assertSame([
            'Motto: textarea, everyone, required', 'Seen at & with: text, everyone, in posts', 'Notes: text, staff', 'Sex: choice, members [Undisclosed|Male|Female|Other]',
        ], $this->profileFields());
        self::assertSame(['Motto' => "Early to bed\nand so on", 'Seen at & with' => 'Lake, Beach', 'Notes' => 'Pays late', 'Sex' => 'Female'], $this->answers(2));
        self::assertSame([], $this->answers(3));
        self::assertMatchesRegularExpression('/Profile answers their field cannot hold\s+1/', $output);
        // Twin let others see the age only, which the board has no way to say.
        self::assertSame([[7, 11, 1990], [29, 2, 0], [0, 0, 0]], [$this->birthday(2), $this->birthday(3), $this->birthday(7)]);
        // Jonas belongs to the team, which nobody ignores here; buddies bring no alerts nobody asked for.
        self::assertSame([[9], []], [$this->others('user_ignores', 2), $this->others('member_follows', 2)]);
    }

    public function testImportsAnnouncements(): void
    {
        $this->fixture->addAnnouncements();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $forum = $this->mapped('forum', 2);
        $threads = [];
        foreach (static::$db->select("SELECT t.*, p.message FROM threads t INNER JOIN import_map m ON m.new_id = t.id AND m.content_type = 'announcement' INNER JOIN posts p ON p.thread_id = t.id ORDER BY m.old_id") as $row) {
            self::assertSame([1, 1], [(int) $row['is_locked'], (int) $row['is_sticky']]);
            $in = static::$db->pairs('SELECT node_id, ends_at FROM thread_announcements WHERE thread_id = ? ORDER BY node_id', [$row['id']]);
            $threads[(string) $row['title']] = [(int) $row['node_id'], (string) $row['username'], (string) $row['state'], (string) $row['message'], array_keys($in)];
        }
        // One for all forums or a category is in the first forum everybody may read, and announced in the others.
        self::assertSame([$forum, 'Admin 2', 'visible', 'We **move** 🙂', [0]], $threads['Moving ♥ soon']);
        self::assertSame([$forum, 'Jonas', 'visible', "Read [the rules](https://example.com/rules).\n\n<Thanks>", []], $threads['Only in General']);
        self::assertSame([$forum, 'Former member', 'visible', 'Hello'], array_slice($threads['For the category'], 0, 4));
        self::assertContains($this->mapped('forum', 7), $threads['For the category'][4]);
        self::assertNotContains($forum, $threads['For the category'][4]);
        self::assertSame([$this->mapped('forum', 7), 'Admin 2', 'moderated', 'Later', []], $threads['Not yet']);
        self::assertCount(4, $threads);
        self::assertMatchesRegularExpression('/Announcements that had ended, left out\s+1\b/', $output);
        self::assertSame(4_000_000_000, (int) $this->scalar("SELECT run_at FROM thread_schedules WHERE action = 'unstick'"));

        // Their addresses lead on, and going on makes none twice.
        $thread = $this->mapped('announcement', 1);
        self::assertStringContainsString("/threads/{$thread}", $this->client->get('/announcements.php?aid=1')->assertStatus(301)->location());
        self::assertStringContainsString("/threads/{$thread}", $this->client->get('/announcement-1.html')->assertStatus(301)->location());
        self::assertSame(0, $this->import()[0]);
        self::assertSame(4, (int) $this->scalar("SELECT COUNT(*) FROM import_map WHERE content_type = 'announcement'"));
    }

    public function testImportsWhatTheTeamKnewAndDecided(): void
    {
        $this->fixture->addModeration();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame([
            ['reason' => 'Spam & ads', 'by' => 'Jonas', 'about' => 'Welcome & hello!', 'note' => "In MyBB it counted 1 point.\nThird time ♥"],
            ['reason' => 'Rude', 'by' => 'Former member', 'note' => 'In MyBB it counted 20 points.', 'state' => 'expired'],
            ['reason' => 'Spam & ads', 'by' => 'Jonas', 'note' => "In MyBB it counted 5 points.\nMy mistake", 'state' => 'withdrawn by Admin 2'],
        ], $this->warningsOf(4));
        self::assertSame(["MyBB: Knows Mira\nCalled on Monday"], $this->notesOf(4));
        self::assertSame([
            'post Jonas: Welcome & hello!' => ['Mira: Against the rules', 'Twin:', 'Former member:'],
            'user Lena: Lena' => ['Mira: The avatar ♥'],
        ], $this->openReports());
        self::assertMatchesRegularExpression('/Open reports of reputation, left out\s+1/', $output);
        self::assertSame([0 => 'Newbie', 250 => 'Senior Member'], $this->titleLadder());
        // Whoever could not post, or only with approval; both ended for Jonas.
        self::assertSame([[4_000_000_000, ''], [0, ''], null], [$this->holdOf(9), $this->holdOf(7), $this->holdOf(3)]);
        self::assertSame(['legal-notice' => ['Legal ♥ notice', "**Mira**\nHamburg [here](https://example.com)", true], 'draft' => ['Draft', 'Not yet', false]], $this->ownPages());
        self::assertSame([[true, 'last_post'], [false, 'created']], [$this->countsAndSorts(2), $this->countsAndSorts(9)]);
        self::assertSame([['Boss'], ['spam.example', '*.junk.example']], [$this->addedLines(Setting::ReservedUsernames), $this->addedLines(Setting::BlockedEmailDomains)]);

        self::assertSame(0, $this->import()[0]);
        self::assertSame([3, 1, 2, 2], [count($this->warningsOf(4)), count($this->notesOf(4)), count($this->openReports()), count($this->ownPages())]);
    }

    public function testImportsWhoMayWriteInEachForum(): void
    {
        [, $output] = $this->import();
        $this->createMember('Reader');
        // General, the staff archive, Support, News (members answer only), Applications (which wait for approval).
        $forums = [2, 4, 7, 9, 10];
        self::assertSame(['tr', '', 'tr', 'r', 't?'], array_map(fn (int $forum): string => $this->writes('Reader', $forum), $forums));
        // What her other group may, its settings for the forum missing, is what it may everywhere.
        self::assertSame(['tr', '', 'tr', 'tr', 'tr'], array_map(fn (int $forum): string => $this->writes('Mira', $forum), $forums));
        self::assertSame(['tr', 'tr', 'tr', 'tr', 'tr'], array_map(fn (int $forum): string => $this->writes('Jonas', $forum), $forums));
        self::assertStringContainsString('they cannot reply there until you allow it: Applications (Registered).', $output);
    }

    public function testNobodyMayDoMoreThanBefore(): void
    {
        $db = $this->fixture->connection();
        foreach ([20 => ['Readers', 1, 0], 21 => ['Club', 0, 1], 22 => ['Old hands', 1, 0]] as $id => [$title, $reads, $writes]) {
            $db->insert('mybb_usergroups', [
                'gid' => $id, 'type' => 1, 'title' => $title, 'canview' => 1, 'canviewthreads' => $reads, 'isbannedgroup' => 0, 'cancp' => 0, 'issupermod' => 0, 'canmodcp' => 0,
                'canpostthreads' => $writes, 'canpostreplys' => $writes, 'modposts' => $id === 21 ? 1 : 0,
            ], idColumn: null);
        }
        foreach ([[7, 20, ''], [9, 21, ''], [2, 2, '8,21'], [8, 2, '21'], [11, 22, ''], [3, 3, '22']] as [$member, $group, $others]) {
            $db->update('mybb_users', ['usergroup' => $group, 'additionalgroups' => $others], ['uid' => $member]);
        }
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);

        // The only group of the one member it had wrote nothing. General, then News, where members answer only.
        self::assertSame(['all', '', ''], [$this->reads('Twin', 2), $this->writes('Twin', 2), $this->writes('Twin', 9)]);
        // Half of a group could, by another one: that is refused to all of them. Whoever leaves it gets it back.
        self::assertSame(['', ''], [$this->writes('Modder', 2), $this->writes('Jonas', 2)]);
        // Most of a group could: the one who could not may, now.
        self::assertSame(['all', 'all', 'tr'], [$this->reads('Mira', 2), $this->reads('Nosalt', 2), $this->writes('Mira', 2)]);

        self::assertMatchesRegularExpression('/take them out of the group: Readers \([^)]*General[^)]*\); Old hands \([^)]*General[^)]*\)\./', $output);
        self::assertMatchesRegularExpression('/Some members of these groups could do more there, by another group; that is refused to them now, too: Old hands \([^)]*General/', $output);
        self::assertMatchesRegularExpression('/Here all of them can: Club \([^)]*General[^)]*\)\. Look through these groups\./', $output);
    }

    public function testImportsThreadsAndPostsAsTheBoardsMarkdown(): void
    {
        [, $output] = $this->import();

        // Redirects of moved threads are not threads; threads of forums that are gone stay behind.
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM threads WHERE title = 'Welcome & hello!'"));
        self::assertSame(0, $this->mapped('thread', 6));
        self::assertSame(0, $this->mapped('post', 8));

        $thread = $this->thread($this->mapped('thread', 1));
        self::assertSame(42, (int) $thread['view_count']);
        // Visible: Mira's, Jonas's, the visitor's, the administrator's and the one without smilies.
        self::assertSame(4, (int) $thread['reply_count']);
        $solved = $this->row("SELECT * FROM thread_prefixes WHERE title = 'Solved'") ?? [];
        self::assertSame(['green', (int) $solved['id']], [$solved['style'], (int) $thread['prefix_id']]);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM node_prefixes WHERE prefix_id = ? AND node_id = ?', [$solved['id'], $this->mapped('forum', 7)]));
        $question = (int) $this->scalar("SELECT id FROM thread_prefixes WHERE title = 'Question'");
        self::assertSame([$this->mapped('forum', 2)], array_map(intval(...), static::$db->column('SELECT node_id FROM node_prefixes WHERE prefix_id = ?', [$question])));

        $first = $this->post(1);
        self::assertSame("Welcome to the **new** board 🙂\nSee [our site](https://example.com/a_b):\n[attach=" . $this->mapped('attachment', 1) . ']', $first['message']);
        self::assertSame([1, '192.0.2.1'], [(int) $first['attach_count'], $first['ip']]);

        $reply = $this->post(2);
        self::assertStringStartsWith('[quote="Mira" post=' . $first['id'] . "]\nWelcome to the new board\n[/quote]", $reply['message']);
        self::assertStringContainsString("```\necho \"[b]not bold[/b]\";\n```", $reply['message']);
        self::assertStringContainsString("- one\n- two", $reply['message']);
        self::assertSame([1, $this->mapped('user', 3)], [(int) $reply['edit_count'], (int) $reply['last_edit_user_id']]);

        // A guest's post keeps their name; what looked like formatting or HTML stays text, character references do not.
        $guest = $this->post(3);
        self::assertSame([0, 'Visitor', '2001:db8::3'], [(int) $guest['user_id'], $guest['username'], $guest['ip']]);
        self::assertSame('Hello from a visitor with \*stars\* and <b>literal</b> ♥', $guest['message']);
        self::assertStringContainsString('*stars* and &lt;b&gt;literal&lt;/b&gt; ♥', $guest['message_html']);

        self::assertSame("*Admin* waves\n~~Old~~ text 😀 and http://old.example.com/x & more", $this->post(4)['message']);
        self::assertSame('No smilie :)', $this->post(13)['message']);

        self::assertSame(['deleted', 'moderated'], [$this->post(5)['state'], $this->post(11)['state']]);
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM deletion_log WHERE content_type = 'post' AND content_id = ?", [$this->mapped('post', 5)]));
        $spam = $this->thread($this->mapped('thread', 4));
        self::assertSame(['deleted', MybbFixture::NOW - 2000], [$spam['state'], (int) $this->scalar("SELECT deleted_at FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$spam['id']])]);
        self::assertSame('moderated', $this->thread($this->mapped('thread', 8))['state']);
        $announcement = $this->thread($this->mapped('thread', 2));
        self::assertSame([1, 1], [(int) $announcement['is_sticky'], (int) $announcement['is_locked']]);

        // The picture came over with its downloads; the archive type, the missing file, the file waiting for
        // approval, the one never posted and the one pointing out of the uploads directory did not.
        $attachment = $this->row('SELECT * FROM attachments WHERE id = ?', [$this->mapped('attachment', 1)]) ?? [];
        self::assertSame(['post', (int) $first['id'], 'photo.png', 7], [$attachment['content_type'], (int) $attachment['content_id'], $attachment['filename'], (int) $attachment['view_count']]);
        self::assertFileExists($this->fixture->directory . '/target/storage/attachments/' . $attachment['storage_key']);
        self::assertSame([0, 0, 0, 0, 0], array_map(fn (int $id): int => $this->mapped('attachment', $id), [2, 3, 4, 5, 6]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
        self::assertStringContainsString('Attachment "archive.rar" was left out', $output);
        self::assertStringContainsString('1 attachments were waiting for approval in MyBB and were left out.', $output);
        self::assertMatchesRegularExpression('/Attachment files missing\s+2/', $output);

        $this->page($this->client, '/threads/' . $thread['id'])->assertOk()->assertSee('<strong>new</strong>')->assertSee('Visitor');
        if (static::$db->driver() !== 'mysql') {
            $this->client->get('/search?q=visitor')->assertOk()->assertSee('Welcome &amp; hello!');
        }
    }

    public function testImportsPollsConversationsBansWatchesAndLikes(): void
    {
        self::assertSame(0, $this->import()[0]);
        $thread = $this->mapped('thread', 1);

        $poll = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$thread]) ?? [];
        self::assertSame(['Favourite colour?', 2, 2, 0], [$poll['question'], (int) $poll['voter_count'], (int) $poll['max_choices'], (int) $poll['close_at']]);
        self::assertSame([['Red', 2], ['Blue', 1], ['Green', 0]], array_map(
            static fn (array $row): array => [$row['label'], (int) $row['vote_count']],
            static::$db->select('SELECT label, vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$thread]),
        ));

        // A message, its reply and both members' copies of each are one conversation.
        $hello = $this->row("SELECT * FROM conversations WHERE title = 'Hello Jonas'") ?? [];
        self::assertSame([1, 2], [(int) $hello['reply_count'], (int) $hello['participant_count']]);
        self::assertSame(['How are you?', '**Fine**, thanks'], static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY id', [$hello['id']]));
        self::assertSame(['192.0.2.51'], static::$db->column('SELECT ip FROM conversation_messages WHERE conversation_id = ? AND user_id = ?', [$hello['id'], $this->mapped('user', 2)]));
        // Mira had not read Jonas's answer yet.
        self::assertSame([1, 0], array_map(fn (int $member): int => (int) $this->scalar(
            'SELECT is_unread FROM conversation_participants WHERE conversation_id = ? AND user_id = ?',
            [$hello['id'], $this->mapped('user', $member)],
        ), [2, 3]));

        // Jonas had put it into one of his folders; the other, which is empty, is left out.
        self::assertSame(['Hello Jonas' => 'Friends'], static::$db->pairs(
            'SELECT c.title, f.title FROM conversation_participants p INNER JOIN conversations c ON c.id = p.conversation_id
             INNER JOIN conversation_folders f ON f.id = p.folder_id AND f.user_id = p.user_id WHERE p.user_id = ?',
            [$this->mapped('user', 3)],
        ));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM conversation_folders'));
        // A message to several members is a conversation with each; a blind copy stays blind.
        foreach (['Team meeting', 'Two of you'] as $title) {
            $conversations = static::$db->select('SELECT * FROM conversations WHERE title = ? ORDER BY id', [$title]);
            self::assertCount(2, $conversations, $title);
            foreach ($conversations as $conversation) {
                self::assertSame([0, 2], [(int) $conversation['reply_count'], (int) $conversation['participant_count']]);
            }
        }
        self::assertSame(5, (int) $this->scalar('SELECT COUNT(*) FROM conversations'));
        $jonasMeeting = (int) $this->scalar(
            "SELECT c.id FROM conversations c INNER JOIN conversation_participants p ON p.conversation_id = c.id WHERE c.title = 'Team meeting' AND p.user_id = ?",
            [$this->mapped('user', 3)],
        );
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ? AND user_id = ?', [$jonasMeeting, $this->mapped('user', 2)]));
        self::assertSame(1, (int) $this->scalar('SELECT is_unread FROM conversation_participants WHERE conversation_id = ? AND user_id = ?', [$jonasMeeting, $this->mapped('user', 3)]));

        // Bans that are over are not carried over.
        self::assertSame([1, 0], [(int) $this->member(4)['is_banned'], (int) $this->member(10)['is_banned']]);
        self::assertSame('Spam & ads', $this->scalar('SELECT reason FROM bans WHERE user_id = ?', [$this->mapped('user', 4)]));

        self::assertSame([1, 0], [
            (int) $this->scalar('SELECT notify_email FROM thread_watches WHERE user_id = ? AND thread_id = ?', [$this->mapped('user', 3), $thread]),
            (int) $this->scalar('SELECT notify_email FROM thread_watches WHERE user_id = ? AND thread_id = ?', [$this->mapped('user', 2), $this->mapped('thread', 2)]),
        ]);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM node_watches WHERE user_id = ? AND node_id = ?', [$this->mapped('user', 2), $this->mapped('forum', 2)]));

        // Reputation given for a post is a like; negative reputation and reputation for a member are not.
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM post_reactions'));
        $first = $this->post(1);
        $like = (int) $this->scalar('SELECT reaction_id FROM post_reactions WHERE post_id = ? AND user_id = ?', [$first['id'], $this->mapped('user', 3)]);
        self::assertSame([$like => 1], json_decode((string) $first['reaction_counts'], true));
        self::assertSame(1, (int) $first['reaction_score']);
        self::assertSame(1, (int) $this->member(2)['reaction_score']);
    }

    public function testOldAddressesLeadToWhatWasImported(): void
    {
        self::assertSame(0, $this->import()[0]);
        $thread = "/threads/{$this->mapped('thread', 1)}/welcome-hello";
        $post = '/posts/' . $this->mapped('post', 2);
        $forum = '/forums/' . $this->mapped('forum', 2) . '/general';
        $member = '/members/' . $this->mapped('user', 2) . '/mira';
        $moved = fn (string $uri): string => $this->client->get($uri)->assertStatus(301)->location();

        foreach ([
            '/showthread.php?tid=1' => $thread, '/forum/showthread.php?tid=1&page=2' => $thread, '/showthread.php?tid=1&action=lastpost' => $thread,
            '/showthread.php?tid=1&pid=2' => $post, '/showthread.php?pid=2' => $post,
            // The redirect MyBB left behind when the thread was moved.
            '/showthread.php?tid=3' => $thread,
            '/forumdisplay.php?fid=2' => $forum, '/member.php?action=profile&uid=2' => $member,
            '/attachment.php?aid=1' => '/attachments/' . $this->mapped('attachment', 1),
            '/thread-1.html' => $thread, '/thread-1-page-2.html' => $thread, '/thread-1-lastpost.html' => $thread,
            '/thread-1-post-2.html' => $post, '/post-2.html' => $post, '/forum-2.html' => $forum, '/forum-2-page-3.html' => $forum,
            '/user-2.html' => $member, '/archive/index.php/thread-1.html' => $thread, '/archive/index.php?thread-1.html' => $thread,
            '/archive/index.php' => '/',
        ] as $old => $new) {
            self::assertSame($new, $moved($old), $old);
        }

        foreach (['/forumdisplay.php?fid=3', '/showthread.php?tid=5', '/thread-5.html', '/showthread.php?tid=4', '/showthread.php?tid=999',
            '/forum-6.html', '/attachment.php?aid=2', '/user-999.html', '/member.php?action=profile&uid=abc', '/member.php?action=register', '/announcement-1.html', '/about.html'] as $uri) {
            $this->client->get($uri)->assertStatus(404);
        }
        $moderator = $this->newClient();
        $moderator->login('Jonas', 'test12345')->assertRedirect('/');
        $moderator->get('/thread-5.html')->assertStatus(301);
    }

    public function testThreadToolsBecomeMacrosAndOthersAreLeftOut(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $macros = static::$db->select('SELECT * FROM mod_macros ORDER BY id');
        self::assertCount(1, $macros);
        $macro = \Inferno\Moderation\Macro::fromRow($macros[0]);
        self::assertSame(['Close & archive', 'Tool 1'], [$macro->title, $macro->description]);
        self::assertSame([$this->mapped('forum', 2), $this->mapped('forum', 7)], $macro->nodeIds);
        $steps = $macro->steps;
        self::assertSame([$this->mapped('forum', 4), $this->mapped('prefix', 1), false, true], [$steps->moveTo, $steps->prefixId, $steps->sticky, $steps->locked]);
        // The moderator's name and the thread's subject, as MyBB put them in.
        self::assertSame('**Closed** by {moderator}: "{thread}" is solved.', $steps->reply);
        foreach (['Remove spam', 'Open or close'] as $name) {
            self::assertStringContainsString("Moderator tool \"{$name}\" was left out", $output);
        }
        self::assertStringContainsString('Moderator tool "Split posts" works on posts', $output);
    }

    public function testImportsHowMembersGetIntoGroupsWhoLeadsThemAndWhoWaits(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        // At once, on request, by invitation; MyBB's other groups were for administrators to fill, and so they stay.
        self::assertSame(
            [['open', [], [], []], ['request', [2], [7], []], ['invite', [], [], [3]], ['internal', [], [], []]],
            array_map($this->groupRoles(...), [9, 10, 11, 8]),
        );
        // Administrators alone decide about a group whose members moderated.
        self::assertSame(['internal', [], [], []], $this->groupRoles(12));
        self::assertStringContainsString('Members of "Event helpers" were moderators in MyBB', $output);

        $request = $this->row('SELECT note, created_at, actor_user_id FROM group_requests WHERE user_id = ?', [$this->mapped('user', 7)]) ?? [];
        self::assertSame(['I ♥ books', MybbFixture::NOW - 900, 0], [$request['note'], (int) $request['created_at'], (int) $request['actor_user_id']]);
        // Its description was HTML; none of its characters format anything here.
        $this->client->get('/groups/' . $this->mapped('group', 10) . '/book-club')->assertOk()->assertSee('Reading *aloud*, every &quot;Friday&quot;');

        // Jonas answers the invitation he had, though the import does not know who sent it.
        $jonas = $this->newClient();
        $jonas->login('Jonas', 'test12345')->assertRedirect('/');
        $jury = $this->mapped('group', 11);
        $jonas->get("/groups/{$jury}/jury")->assertOk();
        $jonas->post("/groups/{$jury}/join")->assertRedirect("/groups/{$jury}/jury");
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$this->mapped('user', 3), $jury]));
    }

    public function testKeepsWhomNewMembersHadNamedAsTheOneWhoSentThem(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        // Only Jonas: the one who had sent Twin has no account any more.
        self::assertSame(
            [[$this->mapped('user', 3), $this->mapped('user', 2), 0, MybbFixture::NOW - 86400 * 400 + 3]],
            array_map(static fn (array $row): array => [(int) $row['user_id'], (int) $row['inviter_user_id'], (int) $row['invitation_id'], (int) $row['created_at']], static::$db->select('SELECT * FROM invited_members')),
        );
        $this->client->login('Admin', self::ADMIN_PASSWORD);
        $this->client->get('/mod/members/' . $this->mapped('user', 3))->assertOk()->assertSee('invited by <a')->assertSee('>Mira</a>');
    }

    public function testRunningTheImportAgainContinuesWithoutDuplicates(): void
    {
        self::assertSame(0, $this->import()[0]);
        $tables = ['users', 'user_groups', 'group_leaders', 'group_requests', 'invited_members', 'nodes', 'thread_prefixes', 'node_prefixes', 'threads', 'posts', 'attachments', 'polls', 'poll_votes',
            'conversations', 'conversation_messages', 'bans', 'thread_watches', 'post_reactions', 'deletion_log', 'mod_macros'];
        $before = array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables);

        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame($before, array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables));
    }

    public function testRefusesAnotherVersionAndAWrongPrefix(): void
    {
        [$code, $output] = $this->import(['--prefix=forum_']);
        self::assertSame(1, $code);
        self::assertStringContainsString('These tables are missing (is the table prefix "forum_" right?)', $output);

        $this->fixture->connection()->execute("UPDATE mybb_datacache SET cache = ? WHERE title = 'version'", ['a:2:{s:7:"version";s:6:"1.6.18";s:12:"version_code";i:1618;}']);
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('This is MyBB "1.6.18"; the importer reads MyBB 1.8.', $output);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM import_map'));
    }
}
