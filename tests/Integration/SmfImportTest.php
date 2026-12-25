<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\Permission;
use Inferno\Permission\PermissionValue;
use Inferno\Settings\Setting;
use Inferno\Tests\Support\SmfFixture;
use Inferno\User\SystemGroup;
use Override;

final class SmfImportTest extends ImportTestCase
{
    private SmfFixture $fixture;

    #[Override]
    protected function setUp(): void
    {
        // Tests named for SMF 2.0 import a board as SMF 2.0 keeps it.
        $this->fixture = SmfFixture::create(v20: str_contains($this->name(), 'Smf20'));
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
        $this->fixture->addSmileys();
        $this->fixture->addProfiles();
        $this->fixture->addModeration();
        $db = $this->fixture->connection();
        $db->update('smf_members', ['pm_receive_from' => 3], ['id_member' => 7]);
        $db->insert('smf_settings', ['variable' => 'postmod_active', 'value' => '1'], idColumn: null);
        $db->execute("UPDATE smf_board_permissions SET permission = 'post_unapproved_replies_any' WHERE permission = 'post_reply_own' AND id_profile = 5");
    }

    #[Override]
    protected function source(): string
    {
        return 'smf';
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

        // The administrator's name was taken by the board's own administrator, whose old account is theirs here.
        $founder = $this->member(1);
        self::assertSame(['Admin 2', SystemGroup::Administrator->value], [$founder['username'], (int) $founder['primary_group_id']]);
        self::assertSame(1, $this->mapped('user', 8));

        // Members are known by the name SMF showed, not the one they signed in with.
        $mira = $this->member(2);
        self::assertSame(['Mira', 'mira@old.example', 'de', 'America/Toronto'], [$mira['username'], $mira['email'], $mira['locale'], $mira['timezone']]);
        self::assertSame(['https://mira.example', 'Hamburg', 'Night & owl'], [$mira['website'], $mira['location'], $mira['custom_title']]);
        self::assertSame('*Cheers, Mira* 🙂', $mira['signature']);
        self::assertSame(0, (int) $mira['show_online']);
        self::assertFileExists($this->fixture->directory . '/target/public/data/avatars/0/' . $mira['id'] . '-lg.webp');
        $team = (int) $this->scalar("SELECT id FROM user_groups WHERE title = 'Team & Friends'");
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM user_group_members WHERE user_id = ? AND group_id = ?', [$mira['id'], $team]));
        // Names keep the colour closest to theirs; grey ones keep the text colour.
        self::assertSame(['rose', ''], [$this->scalar("SELECT style FROM user_groups WHERE title = 'Team & Friends'"), $this->scalar("SELECT style FROM user_groups WHERE title = 'VIP'")]);
        self::assertMatchesRegularExpression('/Members who now sign in with the name others saw or their e-mail address\s+1/', $output);

        // A global moderator, with an hour offset and an avatar from SMF's gallery; one from elsewhere stays there.
        $jonas = $this->member(3);
        self::assertSame([SystemGroup::Moderator->value, 'America/St_Johns', 1], [(int) $jonas['primary_group_id'], $jonas['timezone'], (int) $jonas['avatar_version']]);
        self::assertSame(0, (int) $this->member(4)['avatar_version']);
        self::assertSame(['email_pending', 'moderated', 'disabled'], [$this->member(5)['state'], $this->member(6)['state'], $this->member(13)['state']]);
        self::assertSame('member-7@import.invalid', $this->member(7)['email']);
        self::assertSame('', $this->member(9)['password_hash']);
        self::assertMatchesRegularExpression('/Members who must set a new password\s+1/', $output);

        // Groups: post-count groups become titles, SMF's board moderators were a role; powers of a group are pointed out.
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM user_groups WHERE title IN ('Newbie', 'Jr. Member', 'Full Member', 'Moderator', 'Global Moderator')"));
        self::assertSame([0 => 'Newbie', 50 => 'Jr. Member', 100 => 'Full Member'], $this->titleLadder());
        self::assertStringContainsString('Members of "Helpers" could moderate members in SMF', $output);
        self::assertStringContainsString("SMF's board moderators were not carried over", $output);

        // Passwords keep working, signing in with the shown name or the e-mail address, and are replaced on sign-in.
        $this->newClient()->login('Mira', 'Mira-pass-1234')->assertRedirect('/');
        self::assertStringStartsWith('$argon2id$', $this->member(2)['password_hash']);
        $this->newClient()->login('mira@old.example', 'Mira-pass-1234')->assertRedirect('/');
        // A hash SMF 2.0 made, still on a 2.1 board.
        $this->newClient()->login('Jonas', 'test12345')->assertRedirect('/');
        $this->newClient()->login('Admin 2', 'Founder-pass-123')->assertRedirect('/');
        $this->newClient()->login('Jonas', 'wrong-password')->assertRedirect('/login');
        $this->newClient()->login('mira_login', 'Mira-pass-1234')->assertRedirect('/login');
    }

    public function testSmileysOfTheForumsOwnBecomeEmoji(): void
    {
        $this->assertSmileysBecomeEmoji();
    }

    /** SMF 2.0 names one file for all sets of smileys. */
    public function testSmf20SmileysOfTheForumsOwnBecomeEmoji(): void
    {
        $this->assertSmileysBecomeEmoji();
    }

    private function assertSmileysBecomeEmoji(): void
    {
        $this->fixture->addSmileys();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);

        self::assertSame(
            [['shortcode' => 'camp_fire', 'name' => 'Around the "fire"'], ['shortcode' => 'yes_sir', 'name' => 'Yes']],
            static::$db->select('SELECT shortcode, name FROM custom_emoji ORDER BY shortcode'),
        );
        // ":D" is none of this forum's.
        self::assertSame('Glad to be here :camp_fire: :yes_sir: :gone: 🙂 :D', $this->post(9)['message']);
    }


    public function testImportsCategoriesBoardsAndWhoMaySeeThem(): void
    {
        [, $output] = $this->import();

        self::assertSame(11, (int) $this->scalar('SELECT COUNT(*) FROM nodes'));
        $category = $this->node($this->mapped('category', 1));
        self::assertSame(['category', 'Main & More'], [$category['node_type'], $category['title']]);
        self::assertSame('Other places', $this->node($this->mapped('category', 2))['description']);
        $general = $this->node($this->mapped('forum', 1));
        self::assertSame(['forum', 'General', 'Talk about <anything>', (int) $category['id']], [$general['node_type'], $general['title'], $general['description'], (int) $general['parent_id']]);
        self::assertSame((int) $this->mapped('forum', 2), (int) $this->node($this->mapped('forum', 3))['parent_id']);
        $shop = $this->node($this->mapped('forum', 4));
        self::assertSame(['link', 'https://shop.example', $this->mapped('category', 2)], [$shop['node_type'], $shop['link_url'], (int) $shop['parent_id']]);

        [$staff, $archive, $seniors, $recycle, $lounge] = array_map(fn (int $id): int => $this->mapped('forum', $id), [2, 3, 5, 6, 7]);
        $this->page($this->client, '/forums/' . $general['id'])->assertOk()->assertSee('Welcome &amp; hello!');
        foreach ([$staff, $archive, $seniors, $recycle, $lounge] as $forum) {
            $this->page($this->client, '/forums/' . $forum)->assertStatus(404);
        }

        // SMF kept Mira's other group out of the lounge, whatever else its members may: so does the board. Twin may.
        $member = $this->newClient();
        $member->login('Mira', 'Mira-pass-1234')->assertRedirect('/');
        foreach ([$staff, $seniors, $recycle, $lounge] as $forum) {
            $this->page($member, '/forums/' . $forum)->assertStatus(404);
        }
        $registered = $this->newClient();
        $registered->login('Twin', 'Twin-pass-12345')->assertRedirect('/');
        $this->page($registered, '/forums/' . $lounge)->assertOk();
        $may = fn (string $title): int => (int) $this->scalar(
            'SELECT e.value FROM permission_entries e INNER JOIN user_groups g ON g.id = e.group_id WHERE g.title = ? AND e.node_id = ? AND e.permission = ?',
            [$title, $lounge, Permission::ViewNode->value],
        );
        self::assertSame([PermissionValue::Never->value, PermissionValue::Allow->value, PermissionValue::Allow->value], [$may('Team & Friends'), $may('VIP'), $may('Registered')]);
        self::assertStringContainsString('SMF kept groups out of these boards, and so does the board, whatever else their members may (administrators in them too): Lounge (Team & Friends).', $output);
        // Guests kept out of the shop's link only stop granting it.
        self::assertStringContainsString('here their members still see them where another of their groups may, so check who can: Our shop (guests).', $output);
        self::assertStringContainsString('could see these boards in SMF, which they cannot here until you allow it: Seniors.', $output);

        $moderator = $this->newClient();
        $moderator->login('Jonas', 'test12345')->assertRedirect('/');
        $this->page($moderator, '/forums/' . $archive)->assertOk();
        $this->page($moderator, '/threads/' . $this->mapped('thread', 5))->assertOk()->assertSee('Secret team plans');
        $this->page($moderator, '/forums/' . $seniors)->assertStatus(404);
        $this->page($this->adminClient(), '/forums/' . $seniors)->assertOk();
    }

    public function testImportsProfileFieldsAndIgnoredMembers(): void
    {
        $this->fixture->addProfiles();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame([
            'Gender: choice, everyone, in posts [None|Male|Female]', 'Tent & tarp: choice, everyone, required [Dome|Tunnel & Co|None]', 'Vegetarian: choice, everyone [Yes|No]', 'Notes: textarea, staff',
        ], $this->profileFields());
        self::assertSame(['Gender' => 'Female', 'Tent & tarp' => 'Tunnel & Co', 'Vegetarian' => 'Yes', 'Notes' => 'Pays late'], $this->answers(2));
        // An option that is gone; a box left empty.
        self::assertSame([], $this->answers(3));
        self::assertStringContainsString('members see everything in their own profile here: For the team.', $output);
        // Jonas belongs to the team, which nobody ignores here.
        self::assertSame([[10], []], [$this->others('user_ignores', 2), $this->others('member_follows', 2)]);
        self::assertSame([$this->mapped('forum', 3)], static::$db->ints('SELECT node_id FROM node_ignores WHERE user_id = ?', [$this->mapped('user', 2)]));
    }

    public function testImportsWhatTheTeamKnewAndDecided(): void
    {
        $this->fixture->addModeration();
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame([
            ['reason' => 'Rude "words"', 'by' => 'Jonas', 'message' => "Your post\n\nPlease stop.\nThe team", 'note' => 'In SMF it raised the warning level by 20 %.'],
            ['reason' => 'Only told', 'by' => 'Old & gone'],
        ], $this->warningsOf(4));
        self::assertSame(['Jonas: The warning level in SMF was lowered by 10 %. Better now'], $this->notesOf(4));
        // 46 % is below 35 % again after three days.
        self::assertSame([[$this->clock->timestamp() + 3 * 86_400, 'Warning level in SMF: 46 %'], null], [$this->holdOf(7), $this->holdOf(4)]);
        self::assertSame(['post Jonas: Welcome & hello!' => ['Mira: Not "nice"', 'Visitor: Me too'], 'user Lena: Lena' => ['Mira: Her name']], $this->openReports());
        self::assertSame('{"message":"As it was **then**"}', self::scalar('SELECT snapshot FROM report_comments ORDER BY id'));
        self::assertSame([['Webmaster', 'Boss & co'], ['spam.example']], [$this->addedLines(Setting::ReservedUsernames), $this->addedLines(Setting::BlockedEmailDomains)]);
        self::assertStringContainsString('1 banned e-mail address was left out', $output);

        self::assertSame(0, $this->import()[0]);
        self::assertSame([2, 1, 2], [count($this->warningsOf(4)), count($this->notesOf(4)), count($this->openReports())]);
    }

    public function testImportsWhoMayWriteInEachBoard(): void
    {
        $db = $this->fixture->connection();
        $db->insert('smf_settings', ['variable' => 'postmod_active', 'value' => '1'], idColumn: null);
        [, $output] = $this->import();
        $this->createMember('Reader');
        // General, News ("read only"), Applications (which wait for approval), the staff room.
        self::assertSame(['tr', '', 't?', ''], array_map(fn (int $forum): string => $this->writes('Reader', $forum), [1, 8, 9, 2]));
        self::assertSame(['tr', 'r', 't?', ''], array_map(fn (int $forum): string => $this->writes('Mira', $forum), [1, 8, 9, 2]));
        self::assertSame(['tr', 'tr', 'tr', 'tr'], array_map(fn (int $forum): string => $this->writes('Jonas', $forum), [1, 8, 9, 2]));
        self::assertStringContainsString('they cannot reply there until you allow it: Applications (regular members).', $output);
    }

    public function testWithoutSmfsModerationOfPostsItsPermissionsForItMeanNothing(): void
    {
        self::assertSame(0, $this->import()[0]);
        self::assertSame(['tr', '', ''], array_map(fn (int $forum): string => $this->writes('Twin', $forum), [1, 8, 9]));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM nodes WHERE moderate_threads = ?', [true]));
    }

    public function testNobodyMayDoMoreThanBefore(): void
    {
        $db = $this->fixture->connection();
        // The helper's one group is listed for no board; the group his number of posts brings is for the market.
        $db->insert('smf_boards', [
            'id_board' => 10, 'id_cat' => 1, 'id_parent' => 0, 'child_level' => 0, 'board_order' => 10, 'name' => 'Market', 'description' => '', 'member_groups' => '0,4', 'id_profile' => 1, 'redirect' => '', 'deny_member_groups' => '',
        ], idColumn: null);
        $db->insert('smf_board_permissions', ['id_group' => 4, 'id_profile' => 1, 'permission' => 'post_reply_any', 'add_deny' => 1], idColumn: null);
        // What SMF denies a group, no other gives its members: not even to one who moderates everywhere.
        $db->insert('smf_settings', ['variable' => 'permission_enable_deny', 'value' => '1'], idColumn: null);
        $db->update('smf_members', ['additional_groups' => '9'], ['id_member' => 3]);
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);

        self::assertSame(['', 'all'], [$this->reads('Helper', 1), $this->reads('Twin', 1)]);
        self::assertSame(['all', 'r', 'tr'], [$this->reads('Helper', 10), $this->writes('Helper', 10), $this->writes('Twin', 10)]);
        self::assertSame(['tr', 'r'], [$this->writes('Jonas', 1), $this->writes('Jonas', 8)]);
        // The lounge was closed to friends of the team for good, and not for those who moderate, either.
        self::assertStringContainsString('take them out of the group: Helpers (General, Lounge, Our shop, News, Applications, Market); Team & Friends (Lounge); Moderators (Lounge, Our shop).', $output);
    }

    public function testImportsTopicsAndPostsAsTheBoardsMarkdown(): void
    {
        [, $output] = $this->import();

        // The notice left where topic 1 was moved from is not a thread, and its message no post.
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM threads WHERE title = 'Welcome & hello!'"));
        self::assertSame($this->mapped('thread', 1), $this->mapped('thread', 3));
        self::assertSame(0, $this->mapped('post', 15));
        self::assertSame([0, 0], [$this->mapped('thread', 6), $this->mapped('post', 8)]);

        $thread = $this->thread($this->mapped('thread', 1));
        self::assertSame([42, 5], [(int) $thread['view_count'], (int) $thread['reply_count']]);

        $first = $this->post(1);
        self::assertSame("Welcome to the **new** board 🙂\nSee [our site](https://example.com/a_b):\n[attach=" . $this->mapped('attachment', 1) . ']', $first['message']);
        self::assertSame([1, '192.0.2.1'], [(int) $first['attach_count'], $first['ip']]);

        $reply = $this->post(2);
        self::assertStringStartsWith('[quote="Mira" post=' . $first['id'] . "]\nWelcome to the new board\n[/quote]", $reply['message']);
        self::assertStringContainsString("```\necho \"[b]not bold[/b]\";\n  indented\n```", $reply['message']);
        self::assertStringContainsString("- one\n- two", $reply['message']);
        self::assertSame([1, $this->mapped('user', 3)], [(int) $reply['edit_count'], (int) $reply['last_edit_user_id']]);

        $guest = $this->post(3);
        self::assertSame([0, 'Visitor', '2001:db8::3'], [(int) $guest['user_id'], $guest['username'], $guest['ip']]);
        self::assertSame('Hello from a visitor with \*stars\* and <b>literal</b> ♥ 😀', $guest['message']);
        self::assertSame("*Admin* waves\n~~Old~~ text 😀 and http://old.example.com/x & more", $this->post(4)['message']);
        self::assertSame('No smiley :)', $this->post(13)['message']);

        // A member named by id is a mention; a moment is a date; smileys of SMF's own, text kept from BBCode, a video, a second folder.
        self::assertSame(
            "@Jonas, see 2023-11-14 22:13 UTC:  😁 😳 😎\n\\[b\\]raw\\[/b\\]\n\nhttps://www.youtube.com/watch?v=dQw4w9WgXcQ\n\n[attach=" . $this->mapped('attachment', 2) . "]\nGhost",
            $this->post(14)['message'],
        );
        $this->page($this->client, '/threads/' . $thread['id'])->assertOk()->assertSee('<strong>new</strong>')->assertSee('Visitor');

        // What the recycle bin held is back where it was, deleted; what came from nowhere known stays in it.
        $recycled = $this->post(5);
        self::assertSame([(int) $thread['id'], 'deleted'], [(int) $recycled['thread_id'], $recycled['state']]);
        $spam = $this->thread($this->mapped('thread', 4));
        self::assertSame([$this->mapped('forum', 1), 'deleted'], [(int) $spam['node_id'], $spam['state']]);
        self::assertSame(SmfFixture::NOW - 3000, (int) $this->scalar("SELECT deleted_at FROM deletion_log WHERE content_type = 'thread' AND content_id = ?", [$spam['id']]));
        self::assertSame([$this->mapped('forum', 6), 'visible'], [(int) $this->thread($this->mapped('thread', 9))['node_id'], $this->thread($this->mapped('thread', 9))['state']]);
        self::assertStringContainsString("SMF's recycle bin is a forum here", $output);

        self::assertSame(['moderated', 'moderated'], [$this->post(11)['state'], $this->thread($this->mapped('thread', 8))['state']]);
        $announcement = $this->thread($this->mapped('thread', 2));
        self::assertSame([1, 1], [(int) $announcement['is_sticky'], (int) $announcement['is_locked']]);

        // The photo with its downloads, the one in the second folder and the one named as before SMF 2.0 came over;
        // the missing file, the one waiting for approval, the thumbnail and the archive type did not.
        $attachment = $this->row('SELECT * FROM attachments WHERE id = ?', [$this->mapped('attachment', 1)]) ?? [];
        self::assertSame(['post', (int) $first['id'], 'photo.png', 7], [$attachment['content_type'], (int) $attachment['content_id'], $attachment['filename'], (int) $attachment['view_count']]);
        self::assertFileExists($this->fixture->directory . '/target/storage/attachments/' . $attachment['storage_key']);
        self::assertSame((int) $this->post(9)['id'], (int) $this->scalar('SELECT content_id FROM attachments WHERE id = ?', [$this->mapped('attachment', 8)]));
        self::assertSame([0, 0, 0, 0], array_map(fn (int $id): int => $this->mapped('attachment', $id), [3, 4, 5, 7]));
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));
        self::assertStringContainsString('Attachment "archive.rar" was left out', $output);
        self::assertStringContainsString('1 attachments were waiting for approval in SMF and were left out.', $output);
        self::assertMatchesRegularExpression('/Attachment files missing\s+1/', $output);
    }

    public function testImportsPollsConversationsBansWatchesAndLikes(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $thread = $this->mapped('thread', 1);

        $poll = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$thread]) ?? [];
        self::assertSame(['Favourite colour?', 2, 2, 1, 'after_vote', 0], [$poll['question'], (int) $poll['voter_count'], (int) $poll['max_choices'], (int) $poll['change_vote'], $poll['results'], (int) $poll['close_at']]);
        self::assertSame([['Red', 2], ['Blue & grey', 1], ['Green', 0]], array_map(
            static fn (array $row): array => [$row['label'], (int) $row['vote_count']],
            static::$db->select('SELECT label, vote_count FROM poll_options WHERE thread_id = ? ORDER BY display_order', [$thread]),
        ));
        self::assertStringContainsString('3 votes of guests were not carried over', $output);
        // Locked by hand: closed with the topic's last post.
        $locked = $this->row('SELECT * FROM polls WHERE thread_id = ?', [$this->mapped('thread', 2)]) ?? [];
        self::assertSame(['after_close', SmfFixture::NOW - 90000], [$locked['results'], (int) $locked['close_at']]);

        // A message and its reply are one conversation; Mira had not read the reply.
        $hello = $this->row("SELECT * FROM conversations WHERE title = 'Hello Jonas'") ?? [];
        self::assertSame([1, 2], [(int) $hello['reply_count'], (int) $hello['participant_count']]);
        self::assertSame(['How are you?', '**Fine**, thanks'], static::$db->column('SELECT message FROM conversation_messages WHERE conversation_id = ? ORDER BY id', [$hello['id']]));
        self::assertSame([1, 0], array_map(fn (int $member): int => (int) $this->scalar(
            'SELECT is_unread FROM conversation_participants WHERE conversation_id = ? AND user_id = ?',
            [$hello['id'], $this->mapped('user', $member)],
        ), [2, 3]));

        // A blind copy is a conversation of its own with the sender, so Mira never learns of it.
        $meetings = static::$db->select("SELECT * FROM conversations WHERE title = 'Team meeting' ORDER BY id");
        self::assertCount(2, $meetings);
        $jonasMeeting = (int) $this->scalar(
            "SELECT c.id FROM conversations c INNER JOIN conversation_participants p ON p.conversation_id = c.id WHERE c.title = 'Team meeting' AND p.user_id = ?",
            [$this->mapped('user', 3)],
        );
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM conversation_participants WHERE conversation_id = ? AND user_id = ?', [$jonasMeeting, $this->mapped('user', 2)]));
        self::assertSame(1, (int) $this->scalar('SELECT is_unread FROM conversation_participants WHERE conversation_id = ? AND user_id = ?', [$jonasMeeting, $this->mapped('user', 3)]));

        // Labels become folders.
        self::assertSame(['Team meeting' => 'Work & more'], static::$db->pairs(
            'SELECT c.title, f.title FROM conversation_participants p INNER JOIN conversations c ON c.id = p.conversation_id
             INNER JOIN conversation_folders f ON f.id = p.folder_id AND f.user_id = p.user_id WHERE p.user_id = ?',
            [$this->mapped('user', 2)],
        ));
        self::assertSame(['Team meeting' => 'Secret'], static::$db->pairs(
            'SELECT c.title, f.title FROM conversation_participants p INNER JOIN conversations c ON c.id = p.conversation_id
             INNER JOIN conversation_folders f ON f.id = p.folder_id AND f.user_id = p.user_id WHERE p.user_id = ?',
            [$this->mapped('user', 3)],
        ));
        // Jonas deleted the message to three of them: he has left that conversation.
        $three = $this->row("SELECT * FROM conversations WHERE title = 'Three of us'") ?? [];
        self::assertSame(3, (int) $three['participant_count']);
        self::assertSame(['left', 'active'], array_map(fn (int $member): string => (string) $this->scalar(
            'SELECT state FROM conversation_participants WHERE conversation_id = ? AND user_id = ?',
            [$three['id'], $this->mapped('user', $member)],
        ), [3, 2]));
        // What everyone deleted, and what SMF itself sent, are not conversations.
        self::assertSame(4, (int) $this->scalar('SELECT COUNT(*) FROM conversations'));

        self::assertSame([1, 0, 0], [(int) $this->member(4)['is_banned'], (int) $this->member(10)['is_banned'], (int) $this->member(12)['is_banned']]);
        self::assertSame('Spam & ads', $this->scalar('SELECT reason FROM bans WHERE user_id = ?', [$this->mapped('user', 4)]));
        // Whoever could read but not post is held back; and in the Lounge posts do not count.
        self::assertSame([[0, 'Calm down'], null], [$this->holdOf(12), $this->holdOf(4)]);
        self::assertSame([[true, 'last_post'], [false, 'last_post']], [$this->countsAndSorts(1), $this->countsAndSorts(7)]);
        self::assertStringContainsString("1 of SMF's bans were of IP addresses or host names", $output);

        // E-mail as each member wanted it: Jonas for topics, Mira for the General board, otherwise alerts only.
        $email = fn (string $table, string $column, int $member, int $id): int => (int) $this->scalar(
            "SELECT notify_email FROM {$table} WHERE user_id = ? AND {$column} = ?",
            [$this->mapped('user', $member), $id],
        );
        self::assertSame([1, 0], [$email('thread_watches', 'thread_id', 3, $thread), $email('thread_watches', 'thread_id', 2, $this->mapped('thread', 2))]);
        self::assertSame([1, 0], [$email('node_watches', 'node_id', 2, $this->mapped('forum', 1)), $email('node_watches', 'node_id', 3, $this->mapped('forum', 1))]);

        // Likes of posts; the board's administrator liked as Keeper.
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM post_reactions'));
        $first = $this->post(1);
        self::assertSame(2, (int) $first['reaction_score']);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM post_reactions WHERE post_id = ? AND user_id = 1', [$first['id']]));
    }

    public function testOldAddressesLeadToWhatWasImported(): void
    {
        self::assertSame(0, $this->import()[0]);
        $thread = "/threads/{$this->mapped('thread', 1)}/welcome-hello";
        $post = '/posts/' . $this->mapped('post', 2);
        $forum = '/forums/' . $this->mapped('forum', 1) . '/general';
        $member = '/members/' . $this->mapped('user', 2) . '/mira';
        $moved = fn (string $uri): string => $this->client->get($uri)->assertStatus(301)->location();

        foreach ([
            '/index.php?topic=1.0' => $thread, '/forum/index.php?topic=1.15' => $thread, '/index.php?topic=1.new;topicseen' => $thread,
            '/index.php?topic=1.msg2' => $post, '/index.php?msg=2' => $post, '/index.php?board=1.0' => $forum,
            '/index.php?action=profile;u=2' => $member, '/index.php?action=profile&u=2' => $member,
            '/index.php?action=dlattach;topic=1.0;attach=1' => '/attachments/' . $this->mapped('attachment', 1),
            // Where topic 1 was moved from.
            '/index.php?topic=3.0' => $thread,
            '/index.php/topic,1.0.html' => $thread, '/forum/index.php/topic,1.msg2.html' => $post, '/index.php/board,1.0.html' => $forum,
            '/index.php/action,profile/u,2.html' => $member,
            '/index.php?action=search' => '/', '/index.php' => '/',
        ] as $old => $new) {
            self::assertSame($new, $moved($old), $old);
        }

        foreach (['/index.php?topic=5.0', '/index.php?topic=999.0', '/index.php?board=2.0', '/index.php?action=profile;u=999',
            '/index.php?action=dlattach;attach=7', '/index.php/topic,999.0.html', '/index.php?msg=abc', '/index.php/board,2.0.html'] as $uri) {
            $this->client->get($uri)->assertStatus(404);
        }
        $moderator = $this->newClient();
        $moderator->login('Jonas', 'test12345')->assertRedirect('/');
        $moderator->get('/index.php?topic=5.0')->assertStatus(301);
    }

    public function testImportsHowMembersGetIntoGroupsWhoLeadsThemAndWhoWaits(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertGroups($output);
        self::assertStringContainsString('1 request to join a group had no answer yet', $output);

        $team = $this->mapped('group', 9);
        $address = "/groups/{$team}/team-friends";
        foreach (['/index.php?action=groups;sa=members;group=9', '/forum/index.php?action=groups&sa=members&group=9'] as $old) {
            self::assertSame($address, $this->client->get($old)->assertStatus(301)->location(), $old);
        }
        // Its description was plain text to SMF.
        $this->client->get($address)->assertOk()->assertSee('For [friends] &amp; helpers');
        foreach ([14, 11, 10, 1, 99] as $group) {
            $this->client->get('/index.php?action=groups;sa=members;group=' . $group)->assertStatus(404);
        }
        self::assertSame('/', $this->client->get('/index.php?action=groups')->assertStatus(301)->location());
    }

    private function assertGroups(string $output): void
    {
        // On request, open to everyone, filled by its moderators, invisible.
        self::assertSame(
            [['request', [2], [7], []], ['open', [], [], []], ['invite', [3], [], []], ['private', [], [], []]],
            array_map($this->groupRoles(...), [9, 12, 13, 14]),
        );
        // Administrators alone decide about protected groups, private ones without moderators, and those that could moderate.
        self::assertSame(array_fill(0, 3, ['internal', [], [], []]), array_map($this->groupRoles(...), [11, 15, 10]));
        self::assertStringContainsString('Members of "Helpers" could moderate members in SMF', $output);
        self::assertSame(
            ['I know "everyone"', SmfFixture::NOW - 999],
            [(string) $this->scalar('SELECT note FROM group_requests WHERE group_id = ?', [$this->mapped('group', 9)]), (int) $this->scalar('SELECT created_at FROM group_requests WHERE group_id = ?', [$this->mapped('group', 9)])],
        );
    }

    public function testImportsAnSmf20Board(): void
    {
        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        $this->assertGroups($output);

        // Passwords hashed with sha1, the location as a column, the time zone as hours from the board's.
        $this->newClient()->login('Mira', 'Mira-pass-1234')->assertRedirect('/');
        $mira = $this->member(2);
        self::assertSame(['Hamburg', 'Europe/Berlin'], [$mira['location'], $mira['timezone']]);
        self::assertSame('America/St_Johns', $this->member(3)['timezone']);

        // Line breaks as <br />, addresses as text, quotes linked by topic and message, files without ".dat".
        $first = $this->post(1);
        self::assertSame("Welcome to the **new** board 🙂\nSee [our site](https://example.com/a_b):\n[attach=" . $this->mapped('attachment', 1) . ']', $first['message']);
        self::assertSame('192.0.2.1', $first['ip']);
        self::assertStringStartsWith('[quote="Mira" post=' . $first['id'] . ']', $this->post(2)['message']);
        self::assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM attachments'));

        // SMF 2.0 had no notices for moved topics: the topic is one like any other. Nor did it deny groups boards.
        self::assertSame('MOVED: Welcome', $this->thread($this->mapped('thread', 3))['title']);
        self::assertStringNotContainsString('SMF kept groups out', $output);
        // Notifications were e-mails.
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM thread_watches WHERE notify_email = 0'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM post_reactions'));
    }

    public function testRunningTheImportAgainContinuesWithoutDuplicates(): void
    {
        self::assertSame(0, $this->import()[0]);
        $tables = ['users', 'user_groups', 'group_leaders', 'group_requests', 'nodes', 'threads', 'posts', 'attachments', 'polls', 'poll_votes', 'conversations',
            'conversation_messages', 'conversation_participants', 'bans', 'thread_watches', 'node_watches', 'post_reactions', 'deletion_log'];
        $before = array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables);

        [$code, $output] = $this->import();
        self::assertSame(0, $code, $output);
        self::assertSame($before, array_map(fn (string $table): int => (int) $this->scalar("SELECT COUNT(*) FROM {$table}"), $tables));
    }

    public function testRefusesOtherVersionsBoardsNotInUtf8AndAWrongPrefix(): void
    {
        [$code, $output] = $this->import(['--prefix=forum_']);
        self::assertSame(1, $code);
        self::assertStringContainsString('These tables are missing (is the table prefix "forum_" right?)', $output);

        $source = $this->fixture->connection();
        $source->execute("UPDATE smf_settings SET value = '1.1.21' WHERE variable = 'smfVersion'");
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('This is SMF "1.1.21"; the importer reads SMF 2.0 and 2.1.', $output);

        $source->execute("UPDATE smf_settings SET value = '2.0.19' WHERE variable = 'smfVersion'");
        $source->execute("DELETE FROM smf_settings WHERE variable = 'global_character_set'");
        [$code, $output] = $this->import();
        self::assertSame(1, $code);
        self::assertStringContainsString('does not keep its text in UTF-8', $output);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM import_map'));
    }
}
