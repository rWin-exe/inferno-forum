<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Tests\Support\TestClient;
use Inferno\User\GroupMentions;
use Inferno\User\SystemGroup;
use Inferno\User\UserService;
use Inferno\User\UsernamePolicy;
use Time\Duration;

/**
 * Mentioning a group by its name: who may alert it, who hears of it, and
 * the limits that keep a mention from turning into a mass mailing.
 */
final class GroupMentionsTest extends ForumTestCase
{
    public function testStaffMentionAlertsTheGroupWhileOthersOnlyNameIt(): void
    {
        $admin = $this->adminClient();
        $this->nameGroup($admin, SystemGroup::Moderator->value, 'Moderators', 'mods');
        self::assertSame(
            ['mention_name' => 'mods', 'mention_key' => 'mods', 'mentionable_by' => 'staff'],
            $this->row('SELECT mention_name, mention_key, mentionable_by FROM user_groups WHERE id = ?', [SystemGroup::Moderator->value]),
        );
        // The log names the field people see, not its normalised copies.
        $changes = (string) $this->scalar("SELECT changes FROM admin_log WHERE action = 'group_update' ORDER BY id DESC");
        self::assertStringContainsString('mention_name', $changes);
        self::assertStringNotContainsString('mention_key', $changes);
        self::assertStringNotContainsString('mention_skeleton', $changes);
        $admin->get('/admin/groups')->assertSee('@mods');

        $this->createMember('Jonas', 'Member-pass-5-x', SystemGroup::Moderator->value);
        $claraId = $this->createMember('Clara', 'Member-pass-5-x')->id;
        $this->joinGroups($claraId, SystemGroup::Moderator->value);
        $mira = $this->memberClient('Mira');

        // A member outside the team names the group: a link, but no alerts.
        $thread = $this->startThread($mira, 'Something odd', 'Could @mods have a look?');
        $html = (string) $this->scalar('SELECT message_html FROM posts WHERE id = ?', [$this->thread($thread)['first_post_id']]);
        self::assertStringContainsString('class="mention mention--group"', $html);
        self::assertStringContainsString('href="/members?group=4"', $html);
        self::assertSame(0, $this->groupAlerts());

        // Staff alert every member of the group, primary or secondary.
        $post = $this->reply($admin, $thread, 'Calling @Mods for this one.');
        self::assertSame(['Clara', 'Jonas'], $this->alerted($post));
        $alert = $this->row("SELECT * FROM alerts WHERE alert_type = 'group_mention' AND user_id = ?", [$claraId]) ?? [];
        self::assertSame(['post', $post], [$alert['content_type'], (int) $alert['content_id']]);
        $clara = $this->newClient();
        $clara->login('Clara', 'Member-pass-5-x')->assertRedirect('/');
        $clara->get('/alerts')->assertSee('Admin mentioned your group Moderators in “Something odd”.');
        $clara->get('/account/preferences')->assertSee('someone mentions a group I belong to');

        // Editing a post never alerts, neither does the preview.
        $this->clock->advance(Duration::fromSeconds(5));
        $admin->post("/posts/{$post}/edit", ['message' => 'Calling @mods again.'])->assertRedirect();
        $admin->postJson("/api/preview", ['message' => 'Preview for @mods'])->assertOk()->assertSee('mention--group');
        self::assertSame(2, $this->groupAlerts());
    }

    public function testGroupMembersCanAlertTheirGroupAndOpenGroupsAnyone(): void
    {
        $admin = $this->adminClient();
        $helpers = $this->createGroup($admin, 'Helpers', 'helpers', 'staff');
        $writers = $this->createGroup($admin, 'Writers', 'writers', 'members');
        $clara = $this->memberClient('Clara');
        $this->joinGroups($this->userId('Clara'), $helpers);
        $this->createMember('Ines', 'Member-pass-4-x');
        $this->joinGroups($this->userId('Ines'), $helpers);
        $this->joinGroups($this->userId('Ines'), $writers);
        $mira = $this->memberClient('Mira');

        $thread = $this->startThread($mira, 'Team work', 'Hello @helpers');
        self::assertSame(0, $this->groupAlerts());
        // A member of the group may alert it, though not staff (and never themselves).
        $post = $this->reply($clara, $thread, 'Fellow @helpers, please help.');
        self::assertSame(['Ines'], $this->alerted($post));
        // Anyone may alert an open group.
        $post = $this->reply($mira, $thread, 'Dear @writers!');
        self::assertSame(['Ines'], $this->alerted($post));
        // A mention inside a quote is someone else's: it is shown, but alerts nobody.
        $quoted = $this->reply($mira, $thread, "[quote=\"Mira\" post={$post}]\nDear @writers!\n[/quote]\n\nAgreed.");
        self::assertSame([], $this->alerted($quoted));
        self::assertStringContainsString('mention--group', (string) $this->scalar('SELECT message_html FROM posts WHERE id = ?', [$quoted]));
    }

    public function testEachMemberHearsOnceAndOnlyWhatTheyMayRead(): void
    {
        $admin = $this->adminClient();
        $this->nameGroup($admin, SystemGroup::Moderator->value, 'Moderators', 'mods');
        $jonas = $this->createMember('Jonas', 'Member-pass-5-x', SystemGroup::Moderator->value);
        $kenji = $this->createMember('Kenji', 'Member-pass-5-x', SystemGroup::Moderator->value);
        $lena = $this->createMember('Lena', 'Member-pass-4-x', SystemGroup::Moderator->value);
        $omar = $this->createMember('Omar', 'Member-pass-4-x', SystemGroup::Moderator->value);
        // Kenji ignores the administrator; Lena is banned; Omar has not confirmed his account.
        static::$db->insert('user_ignores', ['user_id' => $kenji->id, 'ignored_user_id' => 1, 'created_at' => $this->clock->timestamp()], idColumn: null);
        static::$db->update('users', ['is_banned' => 1], ['id' => $lena->id]);
        static::$db->update('users', ['state' => 'email_confirm'], ['id' => $omar->id]);

        $thread = $this->startThread($admin, 'Ask the team', 'Hello @Jonas and @mods');
        $post = (int) $this->thread($thread)['first_post_id'];
        // Jonas was mentioned by name: that one alert is enough.
        self::assertSame(['mention'], static::$db->column('SELECT alert_type FROM alerts WHERE user_id = ?', [$jonas->id]));
        self::assertSame([], $this->alerted($post));

        // A group mention in a forum the group cannot read alerts nobody.
        static::$db->insert('permission_entries', ['group_id' => SystemGroup::Moderator->value, 'node_id' => 10, 'permission' => 'forum.view', 'value' => 3], idColumn: null);
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        $hidden = $this->startThread($admin, 'Not for the team', 'Hello @mods', node: 10);
        self::assertSame([], $this->alerted((int) $this->thread($hidden)['first_post_id']));
    }

    public function testMembersOutsideTheTeamAlertGroupsInTenPostsAnHour(): void
    {
        $admin = $this->adminClient();
        $this->createGroup($admin, 'Writers', 'writers', 'members');
        $writers = (int) $this->scalar("SELECT id FROM user_groups WHERE mention_name = 'writers'");
        $this->createMember('Ines', 'Member-pass-4-x');
        $this->joinGroups($this->userId('Ines'), $writers);
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Many calls');

        for ($i = 1; $i <= GroupMentions::PER_HOUR; $i++) {
            $this->reply($mira, $thread, "Call {$i} for @writers");
        }
        self::assertSame(GroupMentions::PER_HOUR, $this->groupAlerts());
        $post = $this->reply($mira, $thread, 'One call too many for @writers');
        self::assertSame([], $this->alerted($post));
        self::assertStringContainsString('mention--group', (string) $this->scalar('SELECT message_html FROM posts WHERE id = ?', [$post]));
        // Posts without a group mention do not count.
        $this->reply($mira, $thread, 'Just talking.');
        // Staff have no allowance.
        for ($i = 1; $i <= GroupMentions::PER_HOUR + 1; $i++) {
            $this->reply($admin, $thread, "Staff call {$i} for @writers");
        }
        self::assertSame(2 * GroupMentions::PER_HOUR + 1, $this->groupAlerts());

        $this->clock->advance(Duration::fromHours(1));
        $mira = $this->newClient();
        $mira->login('Mira', 'Member-pass-4-x')->assertRedirect('/');
        $post = $this->reply($mira, $thread, 'An hour later, @writers');
        self::assertSame(['Ines'], $this->alerted($post));
    }

    public function testAMentionAlertsAtMostTwoHundredMembersMostRecentlyActiveFirst(): void
    {
        $admin = $this->adminClient();
        $writers = $this->createGroup($admin, 'Writers', 'writers', 'members');
        $mira = $this->memberClient('Mira');
        $template = $this->row('SELECT * FROM users WHERE username = ?', ['Mira']) ?? [];
        $policy = $this->app()->container->get(UsernamePolicy::class);
        $count = GroupMentions::MAX_RECIPIENTS + 5;
        for ($i = 0; $i < $count; $i++) {
            $name = 'Writer' . $i;
            $row = ['username' => $name, 'username_key' => $policy->key($name), 'username_skeleton' => $policy->skeleton($name), 'email' => "writer{$i}@example.test",
                'last_activity_at' => 1_700_000_000 + $i] + $template;
            unset($row['id']);
            $id = static::$db->insert('users', $row);
            $this->joinGroups($id, $writers);
        }

        $thread = $this->startThread($mira, 'Everyone!', 'Hello @writers');
        $alerted = $this->alerted((int) $this->thread($thread)['first_post_id']);
        self::assertCount(GroupMentions::MAX_RECIPIENTS, $alerted);
        foreach (['Writer0', 'Writer4'] as $leastActive) {
            self::assertNotContains($leastActive, $alerted);
        }
        self::assertContains('Writer5', $alerted);
        self::assertContains('Writer' . ($count - 1), $alerted);
    }

    public function testGroupNamesAndUsernamesNeverCollide(): void
    {
        $admin = $this->adminClient();
        $this->createMember('Mira', 'Member-pass-4-x');
        $this->nameGroup($admin, SystemGroup::Moderator->value, 'Moderators', 'mods');
        $edit = '/admin/groups/' . SystemGroup::Administrator->value . '/edit';
        $cases = [
            'MIRA' => 'A member has this name, or one that looks alike.',
            'Mods' => 'Another group is mentioned by this name, or by one that looks alike.',
            "m\u{043E}ds" => 'Another group is mentioned by this name, or by one that looks alike.', // a Cyrillic "о"
            'a' => 'Use 2 to 50 letters, digits',
            '-team' => 'Use 2 to 50 letters, digits',
            'the team' => 'Use 2 to 50 letters, digits',
            'team!' => 'Use 2 to 50 letters, digits',
        ];
        foreach ($cases as $name => $error) {
            $response = $admin->post($edit, $this->groupFields('Administrators', $name, 'staff'), ['Referer' => 'http://localhost' . $edit])->assertRedirect($edit);
            $admin->follow($response)->assertSee(htmlspecialchars($error, ENT_QUOTES));
        }
        self::assertSame('', $this->scalar('SELECT mention_name FROM user_groups WHERE id = ?', [SystemGroup::Administrator->value]));
        // A group keeps its own name, and can give it up.
        $this->nameGroup($admin, SystemGroup::Moderator->value, 'Moderators', 'mods');
        $this->nameGroup($admin, SystemGroup::Moderator->value, 'Moderators', '');
        self::assertSame(['', '', ''], array_values($this->row('SELECT mention_name, mention_key, mention_skeleton FROM user_groups WHERE id = ?', [SystemGroup::Moderator->value]) ?? []));

        // Nobody can take a group's name for an account.
        $this->nameGroup($admin, SystemGroup::Moderator->value, 'Moderators', 'mods');
        $users = $this->app()->container->get(UserService::class);
        $taken = 'This username (or one that looks confusingly similar) is already taken.';
        self::assertSame($taken, $users->validateUsername('MODS'));
        self::assertSame($taken, $users->validateUsername('mo_ds', enforceReserved: false));
        self::assertSame($taken, $users->validateUsername('rnods')); // "rn" looks like "m"
        self::assertNull($users->validateUsername('modsquad'));
    }

    public function testTheMemberListShowsGroupsMembersCanMention(): void
    {
        $admin = $this->adminClient();
        $this->nameGroup($admin, SystemGroup::Moderator->value, 'Moderators', 'mods');
        $this->createMember('Jonas', 'Member-pass-5-x', SystemGroup::Moderator->value);
        $claraId = $this->createMember('Clara', 'Member-pass-5-x')->id;
        $this->joinGroups($claraId, SystemGroup::Moderator->value);
        $mira = $this->memberClient('Mira');

        $page = $mira->get('/members?group=4')->assertOk()->assertSee('Members of Moderators')->assertSee('@mods')->assertSee('Jonas')->assertSee('Clara');
        $grid = strstr(strstr($page->body(), 'class="member-grid"') ?: '', 'class="pager-bar"', true) ?: '';
        self::assertStringContainsString('>Jonas<', $grid);
        self::assertStringNotContainsString('>Mira<', $grid);
        $page->assertSee('href="/members?group=4&amp;sort=joined"');
        // The team is public anyway; other groups are not listed.
        $mira->get('/members?group=' . SystemGroup::Administrator->value)->assertOk()->assertSee('Admin');
        $mira->get('/members?group=' . SystemGroup::Registered->value)->assertStatus(404);
        $mira->get('/members?group=999')->assertStatus(404);
        $mira->get('/members?group=mods')->assertStatus(404);
        $mira->get('/members')->assertOk()->assertSee('Mira');
    }

    public function testSuggestionsOfferTheGroupsTheWriterMayAlert(): void
    {
        $admin = $this->adminClient();
        $this->nameGroup($admin, SystemGroup::Moderator->value, 'Moderators', 'mods');
        $this->createGroup($admin, 'Writers', 'writers', 'members');
        $this->createMember('Modest', 'Member-pass-6-x');
        $jonas = $this->memberClient('Jonas');
        $this->joinGroups($this->userId('Jonas'), SystemGroup::Moderator->value);
        $mira = $this->memberClient('Mira');

        $results = $admin->get('/api/members/suggest?q=mo&groups=1')->assertOk()->json()['results'];
        self::assertSame(['group' => true, 'id' => 4, 'username' => 'mods', 'title' => 'Moderators'], $results[0]);
        self::assertSame('Modest', $results[1]['username']);
        self::assertSame(['Modest'], array_column($admin->get('/api/members/suggest?q=mo')->json()['results'], 'username'));
        // Only groups the writer may alert: Mira may alert writers, not moderators; Jonas belongs to the moderators.
        self::assertSame(['Modest'], array_column($mira->get('/api/members/suggest?q=mo&groups=1')->json()['results'], 'username'));
        self::assertSame(['writers'], array_column(array_filter($mira->get('/api/members/suggest?q=wr&groups=1')->json()['results'], static fn (array $r): bool => $r['group'] ?? false), 'username'));
        self::assertSame('mods', $jonas->get('/api/members/suggest?q=mod&groups=1')->json()['results'][0]['username']);
        $this->newClient()->get('/api/members/suggest?q=mo&groups=1')->assertOk()->assertDontSee('mods');

        // The editors of forum posts ask for groups; conversations do not.
        $thread = $this->startThread($mira, 'Editors');
        $mira->follow($mira->get('/threads/' . $thread))->assertOk()->assertSee('data-group-mentions');
        $mira->get('/forums/' . self::GENERAL . '/post-thread')->assertSee('data-group-mentions');
        $mira->get('/conversations/add')->assertOk()->assertDontSee('data-group-mentions');
    }

    public function testConversationsDoNotMentionGroups(): void
    {
        $admin = $this->adminClient();
        $this->nameGroup($admin, SystemGroup::Moderator->value, 'Moderators', 'mods');
        $this->createMember('Jonas', 'Member-pass-5-x', SystemGroup::Moderator->value);
        $this->memberClient('Mira');
        $admin->post('/conversations/add', ['recipients' => 'Mira', 'title' => 'Private', 'message' => 'Shall we ask @mods?'])->assertRedirect();
        $html = (string) $this->scalar('SELECT message_html FROM conversation_messages ORDER BY id DESC');
        self::assertStringContainsString('@mods', $html);
        self::assertStringNotContainsString('mention--group', $html);
        self::assertSame(0, $this->groupAlerts());
    }

    public function testGerman(): void
    {
        $admin = $this->adminClient();
        $this->nameGroup($admin, SystemGroup::Moderator->value, 'Moderatoren', 'mods');
        $jonas = $this->memberClient('Jonas');
        static::$db->update('users', ['primary_group_id' => SystemGroup::Moderator->value, 'locale' => 'de'], ['id' => $this->userId('Jonas')]);
        $thread = $this->startThread($admin, 'Bitte prüfen', 'Hallo @mods');
        $jonas->get('/alerts')->assertSee('Admin hat deine Gruppe Moderatoren in „Bitte prüfen“ erwähnt.');
        $jonas->get('/account/preferences')->assertSee('jemand eine meiner Gruppen erwähnt');
        $jonas->get('/members?group=4')->assertSee('Mitglieder der Gruppe Moderatoren')->assertSee('Alle Mitglieder');
        static::$db->update('users', ['locale' => 'de'], ['id' => 1]);
        $admin->get('/admin/groups/4/edit')->assertSee('Name für Erwähnungen')->assertSee('Wer die Gruppe benachrichtigen darf');
        self::assertGreaterThan(0, $thread);
    }

    private function nameGroup(TestClient $admin, int $groupId, string $title, string $name, string $by = 'staff'): void
    {
        $admin->post("/admin/groups/{$groupId}/edit", $this->groupFields($title, $name, $by))->assertRedirect('/admin/groups');
    }

    private function createGroup(TestClient $admin, string $title, string $name, string $by): int
    {
        $response = $admin->post('/admin/groups/create', $this->groupFields($title, $name, $by))->assertRedirect('/admin/groups/');
        preg_match('~/admin/groups/(\d+)/permissions~', $response->location(), $m);
        return (int) $m[1];
    }

    /**
     * @return array<string, string>
     */
    private function groupFields(string $title, string $name, string $by): array
    {
        $staff = in_array($title, ['Moderators', 'Moderatoren', 'Administrators'], true);
        return ['title' => $title, 'user_title' => '', 'style' => '', 'display_priority' => '100', 'is_staff' => $staff ? '1' : '', 'mention_name' => $name, 'mentionable_by' => $by];
    }

    private function groupAlerts(): int
    {
        return (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'group_mention'");
    }

    /**
     * Who a post alerted through a group, by name.
     *
     * @return list<string>
     */
    private function alerted(int $postId): array
    {
        return array_map(strval(...), static::$db->column(
            "SELECT u.username FROM alerts a JOIN users u ON u.id = a.user_id WHERE a.alert_type = 'group_mention' AND a.content_id = ? ORDER BY u.username",
            [$postId],
        ));
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
