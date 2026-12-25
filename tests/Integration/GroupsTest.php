<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Group\GroupMembership;
use Inferno\Permission\Permission;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\DataExporter;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Time\Duration;

/** Groups members see, join and lead. */
final class GroupsTest extends ForumTestCase
{
    private const int DAY = 86_400;

    public function testMembersJoinAndLeaveAnOpenGroup(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $guest = $this->newClient();
        $guest->get('/')->assertDontSee('href="/groups"', false);

        $group = $this->group($admin, 'Book club', 'open', "We read a book each **month**.\n\n<script>alert(1)</script>");
        $guest->get('/')->assertSee('href="/groups"', false);
        $guest->get('/groups')->assertOk()->assertSee('Book club')->assertSee('We read a book each month.')->assertSee('0 members')->assertDontSee('/groups/' . $group . '/join', false);
        $page = $guest->get("/groups/{$group}/book-club")->assertOk()->assertSee('<strong>month</strong>', false)->assertSee('Log in to join.')->assertSee('Every member can join at once.');
        self::assertStringNotContainsString('<script>alert', $page->body());
        $guest->get("/groups/{$group}")->assertRedirect("/groups/{$group}/book-club");
        $guest->post("/groups/{$group}/join")->assertRedirect('/login');

        $mira->get('/groups')->assertSee('/groups/' . $group . '/join', false);
        $mira->post("/groups/{$group}/join")->assertRedirect("/groups/{$group}/book-club");
        self::assertSame([$group], $this->groupsOf('Mira'));
        $mira->get("/groups/{$group}/book-club")->assertSee('You are now a member of Book club.')->assertSee('You are a member of this group.')->assertSee('data-member="' . $this->userId('Mira') . '"', false);
        $mira->get('/groups')->assertSee('1 member')->assertSee('You are a member')->assertDontSee('/groups/' . $group . '/join', false);
        $guest->get('/members/' . $this->userId('Mira') . '/mira?tab=about')->assertSee('href="/groups/' . $group . '/book-club"', false);
        $guest->get("/members?group={$group}")->assertOk()->assertSee('Mira');

        // Twice is once.
        $mira->post("/groups/{$group}/join")->assertRedirect();
        $mira->get("/groups/{$group}/book-club")->assertSee('That is not possible, or no longer');
        self::assertSame([$group], $this->groupsOf('Mira'));

        $mira->post("/groups/{$group}/leave")->assertRedirect("/groups/{$group}/book-club");
        self::assertSame([], $this->groupsOf('Mira'));
        $mira->get("/groups/{$group}/book-club")->assertSee('You left Book club.')->assertSee('Nobody is in this group yet.');
        $mira->post("/groups/{$group}/join")->assertRedirect();
        self::assertSame([$group], $this->groupsOf('Mira'), 'Whoever left can come back at once.');
    }

    public function testAMembershipBringsTheGroupsRightsAndTakesThemAwayAgain(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $group = $this->group($admin, 'Early birds', 'open');
        // A forum for this group alone.
        $rights = [Permission::ViewNode, Permission::ViewThreads, Permission::ViewOthersThreads];
        foreach ([SystemGroup::Guest->value, SystemGroup::Registered->value] as $other) {
            $admin->post('/admin/nodes/' . self::GENERAL . '/permissions?group=' . $other, ['perm' => [Permission::ViewNode->value => (string) PermissionValue::Deny->value]])->assertRedirect();
        }
        $admin->post('/admin/nodes/' . self::GENERAL . '/permissions?group=' . $group, ['perm' => array_fill_keys(array_map(static fn (Permission $p): string => $p->value, $rights), '1')])->assertRedirect();

        $mira->get('/forums/' . self::GENERAL . '/general-discussion')->assertStatus(404);
        $mira->post("/groups/{$group}/join")->assertRedirect();
        $mira->get('/forums/' . self::GENERAL . '/general-discussion')->assertOk();
        $mira->post("/groups/{$group}/leave")->assertRedirect();
        $mira->get('/forums/' . self::GENERAL . '/general-discussion')->assertStatus(404);
    }

    public function testLeadersDecideAboutRequests(): void
    {
        $admin = $this->adminClient();
        $lena = $this->memberClient('Lena');
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $group = $this->group($admin, 'Beta testers', 'request');
        $this->lead($admin, $group, 'Lena');
        $lena->get('/alerts')->assertSee('You now lead the group Beta testers.');

        $mira->get("/groups/{$group}/beta-testers")->assertSee('Ask to join, and the group’s leaders decide.')->assertSee('Why would you like to join?')->assertDontSee('id="requests"', false);
        $mira->post("/groups/{$group}/join")->assertRedirect();
        self::assertSame([], $this->groupsOf('Mira'), 'Nobody walks past the leaders.');
        $mira->post("/groups/{$group}/request", ['note' => "I test **a lot**.\n\nEvery day."])->assertRedirect("/groups/{$group}/beta-testers");
        $mira->get("/groups/{$group}/beta-testers")->assertSee('Your request was sent.')->assertSee('Your request is waiting');
        $jonas->post("/groups/{$group}/request")->assertRedirect();

        // The leader hears of both, and sees what helps to decide.
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'group_request' AND user_id = ?", [$this->userId('Lena')]));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'group_request' AND user_id = 1"));
        $lena->get('/groups')->assertSee('2 requests');
        $page = $lena->get("/groups/{$group}/beta-testers")->assertOk()->assertSee('data-request="' . $this->userId('Mira') . '"', false)->assertSee("I test **a lot**.\n\nEvery day.");
        self::assertStringNotContainsString('data-badge-count="2"', $page->body());
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'group_request' AND viewed_at = 0"), 'Opening the group reads its alerts.');

        // Not everyone decides.
        $jonas->post("/groups/{$group}/requests/" . $this->userId('Mira') . '/accept')->assertStatus(403);
        $jonas->post("/groups/{$group}/requests/" . $this->userId('Jonas') . '/accept')->assertStatus(403);
        self::assertSame([], $this->groupsOf('Mira'));

        $lena->post("/groups/{$group}/requests/" . $this->userId('Mira') . '/accept')->assertRedirect("/groups/{$group}/beta-testers");
        self::assertSame([$group], $this->groupsOf('Mira'));
        $lena->get("/groups/{$group}/beta-testers")->assertSee('Mira is now a member of the group.');
        $mira->get('/alerts')->assertSee('You are now a member of the group Beta testers.');

        $lena->post("/groups/{$group}/requests/" . $this->userId('Jonas') . '/decline', ['reason' => 'We are full until <spring>'])->assertRedirect();
        self::assertSame([], $this->groupsOf('Jonas'));
        $jonas->get('/alerts')->assertSee('Your request to join the group Beta testers was declined.')->assertSee('We are full until &lt;spring&gt;');
        $jonas->get("/groups/{$group}/beta-testers")->assertSee('Your request to join was declined.')->assertSee('We are full until &lt;spring&gt;')->assertSee('You can try again from')->assertDontSee('Why would you like to join?');
        $jonas->post("/groups/{$group}/request")->assertRedirect();
        self::assertSame('declined', $this->state($group, 'Jonas'), 'Asking again has to wait.');

        // Deciding twice changes nothing.
        $lena->post("/groups/{$group}/requests/" . $this->userId('Jonas') . '/accept')->assertRedirect();
        $lena->get("/groups/{$group}/beta-testers")->assertSee('This request is gone');
        self::assertSame([], $this->groupsOf('Jonas'));

        $this->clock->advance(Duration::fromSeconds(GroupMembership::WAIT_AFTER_DECLINE * self::DAY + 1));
        $jonas = $this->again('Jonas');
        $jonas->post("/groups/{$group}/request")->assertRedirect();
        self::assertSame('requested', $this->state($group, 'Jonas'));
        // Withdrawn: the leader's alert goes with it.
        $jonas->post("/groups/{$group}/withdraw")->assertRedirect();
        self::assertNull($this->state($group, 'Jonas'));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'group_request' AND actor_id = ? AND viewed_at = 0", [$this->userId('Jonas')]));

        // What leaders decided is in the moderation log and in the member's file.
        $admin = $this->adminClient();
        $admin->get('/mod/log')->assertSee('Accepted into a group')->assertSee('Declined a group request')->assertSee('Group: Beta testers')->assertSee('Reason: We are full until &lt;spring&gt;');
        $admin->get('/mod/members/' . $this->userId('Jonas'))->assertSee('Declined a group request');
    }

    public function testRequestsGoToWhoeverManagesMembersWhileNobodyLeads(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $group = $this->group($admin, 'Translators', 'request');
        $mira->post("/groups/{$group}/request", ['note' => 'Ich übersetze gern.'])->assertRedirect();
        self::assertSame([1], static::$db->ints("SELECT user_id FROM alerts WHERE alert_type = 'group_request'"));
        $admin->get('/alerts')->assertSee('asks to join the group Translators.');
        $alert = (int) $this->scalar("SELECT id FROM alerts WHERE alert_type = 'group_request'");
        $admin->get("/alerts/{$alert}/go")->assertRedirect("/groups/{$group}");
        $admin->get("/groups/{$group}/translators")->assertSee('Ich übersetze gern.')->assertSee('Nobody leads this group');
        $admin->post("/groups/{$group}/requests/" . $this->userId('Mira') . '/accept')->assertRedirect();
        self::assertSame([$group], $this->groupsOf('Mira'));
    }

    public function testLeadersInviteAndMembersAnswer(): void
    {
        $admin = $this->adminClient();
        $lena = $this->memberClient('Lena');
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $group = $this->group($admin, 'Night owls', 'invite');
        $this->lead($admin, $group, 'Lena');
        $path = "/groups/{$group}/night-owls";

        $mira->get($path)->assertSee('The group’s leaders invite new members.');
        $mira->post("/groups/{$group}/request")->assertRedirect();
        self::assertNull($this->state($group, 'Mira'), 'There is nothing to ask for in a group by invitation.');
        $mira->post("/groups/{$group}/invite", ['username' => 'Jonas'])->assertStatus(403);

        $lena->post("/groups/{$group}/invite", ['username' => '@mira', 'note' => 'You post at 3 am anyway'])->assertRedirect($path);
        $lena->get($path)->assertSee('You invited Mira.')->assertSee('data-invitation="' . $this->userId('Mira') . '"', false);
        self::assertSame([], $this->groupsOf('Mira'), 'An invitation is an offer.');
        $mira->get('/alerts')->assertSee('invites you to join the group Night owls.');
        $mira->get('/groups')->assertSee('You are invited')->assertSee('Accept invitation');
        $mira->get($path)->assertSee('You post at 3 am anyway');
        $mira->post("/groups/{$group}/join")->assertRedirect($path);
        self::assertSame([$group], $this->groupsOf('Mira'));

        // Turned down: they are left in peace for a while.
        $lena->post("/groups/{$group}/invite", ['username' => 'Jonas'])->assertRedirect($path);
        $jonas->post("/groups/{$group}/refuse")->assertRedirect($path);
        self::assertSame([], $this->groupsOf('Jonas'));
        foreach ([
            'Jonas' => 'Jonas turned down an invitation not long ago.',
            'Mira' => 'Mira is a member of this group already.',
            'Nobody Here' => 'There is no active member with this name.',
        ] as $name => $message) {
            $lena->post("/groups/{$group}/invite", ['username' => $name, 'note' => 'Please?'], ['Referer' => "http://localhost{$path}"])->assertRedirect($path);
            $lena->get($path)->assertSee($message)->assertSee('value="Please?"', false);
        }
        $this->clock->advance(Duration::fromSeconds(GroupMembership::WAIT_AFTER_REFUSAL * self::DAY + 1));
        $lena = $this->again('Lena');
        $lena->post("/groups/{$group}/invite", ['username' => 'Jonas'])->assertRedirect($path);
        self::assertSame('invited', $this->state($group, 'Jonas'));
        $lena->post("/groups/{$group}/invite", ['username' => 'Jonas'], ['Referer' => "http://localhost{$path}"]);
        $lena->get($path)->assertSee('Jonas is already invited.');

        // Taken back: nothing is left to accept.
        $lena->post("/groups/{$group}/invitations/" . $this->userId('Jonas') . '/revoke')->assertRedirect($path);
        $this->again('Jonas')->post("/groups/{$group}/join")->assertRedirect();
        self::assertSame([], $this->groupsOf('Jonas'));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'group_invite' AND user_id = ? AND viewed_at = 0", [$this->userId('Jonas')]));
    }

    public function testInvitingWhoAskedAlreadyLetsThemIn(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $group = $this->group($admin, 'Gardeners', 'request');
        $mira->post("/groups/{$group}/request")->assertRedirect();
        $admin->post("/groups/{$group}/invite", ['username' => 'Mira'])->assertRedirect();
        self::assertSame([$group], $this->groupsOf('Mira'));
        $admin->get("/groups/{$group}/gardeners")->assertSee('Mira had already asked to join and is now a member of the group.');
        self::assertNull($this->state($group, 'Mira'));
    }

    public function testRemovedMembersStayOutForAWhileUnlessInvited(): void
    {
        $admin = $this->adminClient();
        $lena = $this->memberClient('Lena');
        $jonas = $this->memberClient('Jonas');
        $mira = $this->memberClient('Mira');
        $group = $this->group($admin, 'Chess club', 'open');
        $this->lead($admin, $group, 'Lena');
        $lena->post("/groups/{$group}/join")->assertRedirect();
        $jonas->post("/groups/{$group}/join")->assertRedirect();
        $mira->post("/groups/{$group}/join")->assertRedirect();

        $mira->post("/groups/{$group}/members/" . $this->userId('Jonas') . '/remove')->assertStatus(403);
        $lena->get("/groups/{$group}/chess-club")->assertSee("/groups/{$group}/members/" . $this->userId('Jonas') . '/remove', false)->assertDontSee("/groups/{$group}/members/" . $this->userId('Lena') . '/remove', false);
        $lena->post("/groups/{$group}/members/" . $this->userId('Jonas') . '/remove', ['reason' => 'Moved the pieces while Mira was away'])->assertRedirect();
        self::assertSame(['Lena', 'Mira'], $this->membersOf($group));
        $jonas->get('/alerts')->assertSee('You were removed from the group Chess club.')->assertSee('Moved the pieces while Mira was away');
        $jonas->get("/groups/{$group}/chess-club")->assertSee('You were removed from this group.')->assertSee('You can try again from');
        $jonas->post("/groups/{$group}/join")->assertRedirect();
        self::assertSame([], $this->groupsOf('Jonas'), 'An open group is closed to whoever was just removed.');

        $lena->post("/groups/{$group}/invite", ['username' => 'Jonas'])->assertRedirect();
        $jonas->post("/groups/{$group}/join")->assertRedirect();
        self::assertSame([$group], $this->groupsOf('Jonas'), 'The leader changed their mind.');

        $lena->post("/groups/{$group}/members/" . $this->userId('Jonas') . '/remove')->assertRedirect();
        $this->clock->advance(Duration::fromSeconds(GroupMembership::WAIT_AFTER_REMOVAL * self::DAY + 1));
        $this->again('Jonas')->post("/groups/{$group}/join")->assertRedirect();
        self::assertSame([$group], $this->groupsOf('Jonas'));
    }

    public function testLeadersStepDownThemselvesAndOnlyAdministratorsRemoveThem(): void
    {
        $admin = $this->adminClient();
        $lena = $this->memberClient('Lena');
        $kai = $this->memberClient('Kai');
        $group = $this->group($admin, 'Runners', 'open');
        foreach (['Lena', 'Kai'] as $name) {
            $this->lead($admin, $group, $name);
        }
        $lena->post("/groups/{$group}/join")->assertRedirect();
        $kai->post("/groups/{$group}/join")->assertRedirect();

        $kai->post("/groups/{$group}/members/" . $this->userId('Lena') . '/remove')->assertStatus(403);
        $kai->get("/groups/{$group}/runners")->assertDontSee('/members/' . $this->userId('Lena') . '/remove', false);
        $kai->post("/groups/{$group}/step-down")->assertRedirect("/groups/{$group}/runners");
        self::assertSame(['Lena'], $this->leadersOf($group));
        self::assertSame(['Kai', 'Lena'], $this->membersOf($group), 'Who no longer leads the group is still in it.');
        $kai->post("/groups/{$group}/invite", ['username' => 'Admin'])->assertStatus(403);
        $kai->post("/groups/{$group}/step-down")->assertRedirect();
        $kai->get("/groups/{$group}/runners")->assertSee('That is not possible, or no longer');

        $admin->post("/admin/groups/{$group}/leaders/" . $this->userId('Lena') . '/remove')->assertRedirect("/admin/groups/{$group}/edit#leaders");
        self::assertSame([], $this->leadersOf($group));
        $admin->post("/groups/{$group}/members/" . $this->userId('Lena') . '/remove')->assertRedirect();
        self::assertSame(['Kai'], $this->membersOf($group));
        $admin->get('/mod/log')->assertSee('Stopped leading a group');
        $admin->get('/admin/log')->assertSee('Made a member a group leader')->assertSee('Removed a group leader');
        $admin->get('/mod/members/' . $this->userId('Lena'))->assertSee('Made a member a group leader');
    }

    public function testNobodyGetsStaffRightsThroughAGroup(): void
    {
        $admin = $this->adminClient();
        $lena = $this->memberClient('Lena');
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $kai = $this->memberClient('Kai');

        // The board's own groups and staff groups are never open.
        foreach ([SystemGroup::Registered, SystemGroup::Moderator, SystemGroup::Administrator] as $system) {
            $admin->get("/admin/groups/{$system->value}/edit")->assertOk()->assertSee('only administrators decide who is in it')->assertDontSee('value="open"', false)->assertDontSee('id="leaders"', false);
            $this->save($admin, $system->value, ['title' => 'Renamed', 'access' => 'open']);
            self::assertSame('internal', (string) $this->scalar('SELECT access FROM user_groups WHERE id = ?', [$system->value]));
            $mira->post("/groups/{$system->value}/join")->assertStatus(404);
            $admin->post("/admin/groups/{$system->value}/leaders", ['leader' => 'Lena'])->assertRedirect();
            self::assertSame([], $this->leadersOf($system->value));
        }
        $admin->post('/admin/groups/create', ['title' => 'Helpers', 'access' => 'open', 'is_staff' => '1', 'style' => ''], ['Referer' => 'http://localhost/admin/groups/create'])->assertRedirect('/admin/groups/create');
        $admin->get('/admin/groups/create')->assertSee('A group with staff rights is for administrators to fill')->assertSee('value="Helpers"', false);

        // A group that gets a staff right later stops letting anyone in, whatever was open before.
        $group = $this->group($admin, 'Helpers', 'open');
        $this->lead($admin, $group, 'Lena');
        $mira->post("/groups/{$group}/join")->assertRedirect();
        $lena->post("/groups/{$group}/invite", ['username' => 'Jonas'])->assertRedirect();
        $admin->post("/admin/groups/{$group}/permissions", ['perm' => [Permission::ModDeleteAny->value => '1']])->assertRedirect();
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM permission_entries WHERE group_id = ? AND permission = ? AND value > 0', [$group, Permission::ModDeleteAny->value]));

        $jonas->post("/groups/{$group}/join")->assertRedirect();
        $kai->post("/groups/{$group}/join")->assertRedirect();
        self::assertSame(['Mira'], $this->membersOf($group), 'Neither the invitation nor the open door counts any more.');
        $lena->post("/groups/{$group}/invite", ['username' => 'Kai'])->assertStatus(403);
        $lena->post("/groups/{$group}/join")->assertRedirect();
        self::assertSame(['Mira'], $this->membersOf($group));
        $lena->get("/groups/{$group}/helpers")->assertOk()->assertDontSee('id="invite"', false);
        $admin->get("/admin/groups/{$group}/edit")->assertSee('This group has staff rights')->assertDontSee('value="open"', false);
        // Saving it closes it for good.
        $this->save($admin, $group, ['title' => 'Helpers', 'access' => 'internal']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM group_requests WHERE group_id = ?', [$group]));
        $mira->get("/groups/{$group}/helpers")->assertStatus(404);
    }

    public function testAPrivateGroupIsNobodyElsesBusiness(): void
    {
        $admin = $this->adminClient();
        $lena = $this->memberClient('Lena');
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $group = $this->group($admin, 'Surprise party', 'private', 'For the anniversary');
        $this->lead($admin, $group, 'Lena');
        $path = "/groups/{$group}/surprise-party";

        // The public page and footer do not even hint at it.
        $this->newClient()->get('/')->assertDontSee('href="/groups"', false);
        foreach ([$jonas, $this->newClient()] as $outsider) {
            $outsider->get('/groups')->assertOk()->assertDontSee('Surprise party');
            $outsider->get($path)->assertStatus(404);
            $outsider->get("/members?group={$group}")->assertStatus(404);
        }
        foreach (['join', 'request', 'refuse', 'leave', 'withdraw', 'step-down', 'invite'] as $action) {
            $jonas->post("/groups/{$group}/{$action}", ['username' => 'Mira'])->assertStatus(404);
        }

        $lena->post("/groups/{$group}/invite", ['username' => 'Mira'])->assertRedirect($path);
        $mira->get($path)->assertOk()->assertSee('For the anniversary')->assertSee('You are invited to join this group.');
        $mira->post("/groups/{$group}/join")->assertRedirect($path);
        $mira->get('/groups')->assertSee('Surprise party');
        $mira->get("/members?group={$group}")->assertOk()->assertSee('Mira');

        // On her profile, only those who know the group see it.
        $profile = '/members/' . $this->userId('Mira') . '/mira?tab=about';
        $lena->get($profile)->assertSee('Surprise party');
        $admin->get($profile)->assertSee('Surprise party');
        $jonas->get($profile)->assertDontSee('Surprise party');
        $this->newClient()->get($profile)->assertDontSee('Surprise party');

        // Refusing or leaving ends the view of it, so there is a page to go back to.
        $lena->post("/groups/{$group}/invite", ['username' => 'Jonas'])->assertRedirect();
        $jonas->post("/groups/{$group}/refuse")->assertRedirect('/groups');
        $jonas->get('/groups')->assertSee('You turned the invitation down.')->assertDontSee('Surprise party');
        $mira->post("/groups/{$group}/leave")->assertRedirect('/groups');
        $mira->get($path)->assertStatus(404);
    }

    public function testAPrivateGroupIsNotOfferedForMentions(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $group = $this->group($admin, 'Surprise party', 'private');
        $this->save($admin, $group, ['title' => 'Surprise party', 'access' => 'private', 'mention_name' => 'party', 'mentionable_by' => 'members']);
        $admin->post("/groups/{$group}/invite", ['username' => 'Mira'])->assertRedirect();
        $mira->post("/groups/{$group}/join")->assertRedirect();

        self::assertStringContainsString('party', $mira->get('/api/members/suggest?q=par&groups=1')->assertOk()->body());
        self::assertStringNotContainsString('party', $jonas->get('/api/members/suggest?q=par&groups=1')->assertOk()->body());
        $this->startThread($jonas, 'Guessing names', 'Is there a @party group?');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'mention_group'"));
        $jonas->get("/members?group={$group}")->assertStatus(404);
    }

    public function testMembersOfAGroupSeeEachOtherWithoutTheListOfMembers(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $group = $this->group($admin, 'Book club', 'open');
        $mira->post("/groups/{$group}/join")->assertRedirect();
        $permissions = $this->app()->container->get(PermissionService::class);
        foreach ([SystemGroup::Guest->value, SystemGroup::Registered->value] as $everyone) {
            $permissions->saveEntries($everyone, 0, [...$permissions->entries($everyone), Permission::ViewMemberList->value => null]);
        }

        $jonas->get("/groups/{$group}/book-club")->assertOk()->assertSee('You may not see who is in this group.')->assertDontSee('data-member=', false);
        $mira->get("/groups/{$group}/book-club")->assertSee('data-member="' . $this->userId('Mira') . '"', false);
    }

    public function testAdministratorsDescribeGroupsAndNameLeaders(): void
    {
        $admin = $this->adminClient();
        $this->memberClient('Lena');
        $mira = $this->memberClient('Mira');
        $banned = $this->createMember('Blocked');
        static::$db->update('users', ['is_banned' => true], ['id' => $banned->id]);

        $admin->get('/admin/groups/create')->assertOk()->assertSee('Who sees the group, and how members get in')->assertDontSee('id="leaders"', false);
        $group = $this->group($admin, 'Photographers', 'internal', 'Pictures!');
        $admin->get("/admin/groups/{$group}/edit")->assertSee('To give it leaders, first choose how members get in.');
        $admin->post("/admin/groups/{$group}/leaders", ['leader' => 'Lena'])->assertRedirect();
        self::assertSame([], $this->leadersOf($group), 'A group for administrators alone has no leaders.');
        $mira->get("/groups/{$group}/photographers")->assertStatus(404);
        $mira->get('/groups')->assertSee('There are no groups to show yet.');

        $this->save($admin, $group, ['title' => 'Photographers', 'access' => 'request', 'description' => 'Pictures!']);
        $mira->post("/groups/{$group}/request")->assertRedirect();
        $edit = "/admin/groups/{$group}/edit";
        foreach (['Nobody Here', 'Blocked', ''] as $name) {
            $admin->post("/admin/groups/{$group}/leaders", ['leader' => $name], ['Referer' => "http://localhost{$edit}"])->assertRedirect($edit);
            $admin->get($edit)->assertSee('There is no active member with this name.');
        }
        $this->lead($admin, $group, '@lena');
        $this->lead($admin, $group, 'Lena');
        self::assertSame(['Lena'], $this->leadersOf($group));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE action = 'group_leader_add'"), 'Naming someone twice is one change.');
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'group_leader'"));
        $admin->get('/admin/groups')->assertSee('href="/groups/' . $group, false)->assertSee('On request');

        // Back to administrators only: what waited is gone, and so is the page.
        $this->save($admin, $group, ['title' => 'Photographers', 'access' => 'internal', 'description' => 'Pictures!']);
        self::assertNull($this->state($group, 'Mira'));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'group_request' AND viewed_at = 0"));
        $admin->get('/admin/log')->assertSee('Who sees and joins it')->assertSee('On request');

        $admin->post("/admin/groups/{$group}/delete")->assertRedirect('/admin/groups');
        foreach (['group_leaders', 'group_requests'] as $table) {
            self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM {$table}"));
        }
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE content_type = 'group'"));
    }

    public function testAnAdministratorPuttingSomeoneInSettlesTheirRequest(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $group = $this->group($admin, 'Gardeners', 'request');
        $mira->post("/groups/{$group}/request")->assertRedirect();
        $id = $this->userId('Mira');
        $admin->post("/admin/members/{$id}", ['username' => 'Mira', 'email' => $this->user($id)->email, 'state' => 'valid', 'primary_group_id' => '2', 'secondary_groups' => [(string) $group]])->assertRedirect();
        self::assertSame([$group], $this->groupsOf('Mira'));
        self::assertNull($this->state($group, 'Mira'));
    }

    public function testLookingAtTheBoardAsAnotherGroupHidesOnesOwnGroups(): void
    {
        $admin = $this->adminClient();
        $group = $this->group($admin, 'Surprise party', 'private');
        $open = $this->group($admin, 'Book club', 'open');
        $admin->post("/groups/{$open}/join")->assertRedirect();
        $admin->get('/groups')->assertSee('Surprise party')->assertSee('You are a member');
        $admin->post('/admin/view-as', ['group' => (string) SystemGroup::Registered->value])->assertRedirect();
        $admin->get('/groups')->assertDontSee('Surprise party')->assertSee('Book club')->assertDontSee('You are a member');
        $admin->get("/groups/{$group}/surprise-party")->assertStatus(404);
        $admin->get("/groups/{$open}/book-club")->assertOk()->assertDontSee('id="invite"', false);
    }

    public function testDeletingAnAccountAndCleaningUp(): void
    {
        $admin = $this->adminClient();
        $lena = $this->memberClient('Lena');
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $group = $this->group($admin, 'Beta testers', 'request');
        $this->lead($admin, $group, 'Lena');
        $mira->post("/groups/{$group}/request", ['note' => 'Please'])->assertRedirect();
        $jonas->post("/groups/{$group}/request")->assertRedirect();
        $lena->post("/groups/{$group}/requests/" . $this->userId('Jonas') . '/decline')->assertRedirect();

        // The member's own data has both sides.
        $request = $this->exported('Mira')['group_requests.json'];
        self::assertCount(1, $request);
        self::assertSame(['Beta testers', 'requested', 'Please', ''], [$request[0]['group'], $request[0]['state'], $request[0]['note'], $request[0]['reason']]);
        self::assertSame(['Beta testers'], array_column($this->exported('Lena')['led_groups.json'], 'group'));

        $lenaId = $this->userId('Lena');
        $this->app()->container->get(AccountEraser::class)->erase($this->user($lenaId));
        self::assertSame([], $this->leadersOf($group));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM group_requests WHERE actor_user_id = ?', [$lenaId]));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM admin_log WHERE target_label = 'Lena'"));
        self::assertSame('requested', $this->state($group, 'Mira'));

        // Old answers are forgotten; open requests stay.
        $membership = $this->app()->container->get(GroupMembership::class);
        self::assertSame(0, $membership->prune());
        $this->clock->advance(Duration::fromSeconds(GroupMembership::WAIT_AFTER_DECLINE * self::DAY));
        self::assertSame(1, $membership->prune());
        self::assertNull($this->state($group, 'Jonas'));
        self::assertSame('requested', $this->state($group, 'Mira'));
    }

    public function testJoiningIsThrottled(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $group = $this->group($admin, 'Book club', 'open');
        for ($i = 0; $i < 30; $i++) {
            $mira->post("/groups/{$group}/join")->assertRedirect();
        }
        $mira->post("/groups/{$group}/join")->assertStatus(429);
        $mira->post("/groups/{$group}/leave")->assertRedirect();
        self::assertSame([], $this->groupsOf('Mira'), 'Leaving is always possible.');
    }

    public function testMembershipsTakeEffectWithTheGroupsOfPromotions(): void
    {
        // Two changes at once must not lose each other: each works on the member's current groups.
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $first = $this->group($admin, 'First', 'open');
        $second = $this->group($admin, 'Second', 'open');
        $mira->post("/groups/{$first}/join")->assertRedirect();
        $this->app()->container->get(\Inferno\User\UserRepository::class)->addToGroup($this->userId('Mira'), $second);
        $mira->post("/groups/{$first}/leave")->assertRedirect();
        self::assertSame([$second], $this->groupsOf('Mira'));
        $rebuilt = $this->user($this->userId('Mira'))->permissionCombinationId;
        $this->app()->container->get(PermissionService::class)->rebuildAll();
        self::assertSame($rebuilt, $this->user($this->userId('Mira'))->permissionCombinationId);
    }

    private function group(TestClient $admin, string $title, string $access, string $description = ''): int
    {
        $admin->post('/admin/groups/create', ['title' => $title, 'access' => $access, 'description' => $description, 'style' => ''])->assertRedirect('/admin/groups');
        return (int) $this->scalar('SELECT MAX(id) FROM user_groups WHERE title = ?', [$title]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function save(TestClient $admin, int $group, array $fields): void
    {
        $admin->post("/admin/groups/{$group}/edit", ['style' => '', 'mention_name' => '', 'mentionable_by' => 'staff', ...$fields])->assertRedirect();
    }

    private function lead(TestClient $admin, int $group, string $name): void
    {
        $admin->post("/admin/groups/{$group}/leaders", ['leader' => $name])->assertRedirect("/admin/groups/{$group}/edit#leaders");
    }

    /**
     * The lists in a member's own data export.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function exported(string $name): array
    {
        $path = $this->app()->container->get(DataExporter::class)->export($this->user($this->userId($name)));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        try {
            $files = [];
            foreach (['group_requests.json', 'led_groups.json'] as $file) {
                $files[$file] = (array) json_decode((string) $zip->getFromName($file), true);
            }
            return $files;
        } finally {
            $zip->close();
            unlink($path);
        }
    }

    /** Signed in again, after more time than a session lasts. */
    private function again(string $name): TestClient
    {
        $client = $this->newClient();
        $client->login($name, 'Member-pass-' . strlen($name) . '-x')->assertRedirect('/');
        return $client;
    }

    /** @return list<int> the additional groups of a member */
    private function groupsOf(string $name): array
    {
        return static::$db->ints('SELECT group_id FROM user_group_members WHERE user_id = ? ORDER BY group_id', [$this->userId($name)]);
    }

    /** @return list<string> */
    private function membersOf(int $group): array
    {
        return static::$db->strings('SELECT u.username FROM user_group_members m INNER JOIN users u ON u.id = m.user_id WHERE m.group_id = ? ORDER BY u.username', [$group]);
    }

    /** @return list<string> */
    private function leadersOf(int $group): array
    {
        return static::$db->strings('SELECT u.username FROM group_leaders l INNER JOIN users u ON u.id = l.user_id WHERE l.group_id = ? ORDER BY u.username', [$group]);
    }

    private function state(int $group, string $name): ?string
    {
        $state = $this->scalar('SELECT state FROM group_requests WHERE group_id = ? AND user_id = ?', [$group, $this->userId($name)]);
        return is_string($state) ? $state : null;
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }
}
