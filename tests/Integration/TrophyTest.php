<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Privacy\AccountEraser;
use Inferno\Privacy\DataExporter;
use Inferno\Trophy\PromotionService;
use Inferno\Trophy\TrophyService;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Time\Duration;
use ZipArchive;

/**
 * Trophies (criteria, quiet first run, alerts, points, display) and
 * automatic promotions (joining and leaving groups, manual decisions
 * respected, never into groups with staff rights).
 */
final class TrophyTest extends ForumTestCase
{
    public function testMembersEarnTrophiesOnceTheyMeetTheRequirements(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $trophy = $this->createTrophy($admin, ['title' => 'First words', 'description' => 'Wrote a first message.', 'points' => '5', 'icon' => 'message', 'style' => 'blue', 'min_messages' => '1']);
        self::assertSame(0, $this->award(), 'Nobody qualifies yet.');

        $thread = $this->startThread($mira, 'Hello everyone');
        self::assertSame(1, $this->award());
        self::assertSame(0, $this->award(), 'Each trophy is awarded once.');
        self::assertSame(5, (int) $this->scalar("SELECT trophy_points FROM users WHERE username = 'Mira'"));
        self::assertSame([['trophy', $trophy]], array_map(
            static fn (array $row): array => [(string) $row['alert_type'], (int) $row['content_id']],
            static::$db->select('SELECT alert_type, content_id FROM alerts WHERE user_id = ?', [$this->userId('Mira')]),
        ));
        $mira->get('/alerts')->assertSee('You earned the trophy “First words”.');
        $alertId = (int) $this->scalar("SELECT id FROM alerts WHERE alert_type = 'trophy'");
        $mira->get("/alerts/{$alertId}/go")->assertRedirect('/members/' . $this->userId('Mira') . '?tab=trophies');

        $this->newClient()->get("/threads/{$thread}/hello-everyone")->assertSee('Trophy points')->assertSee('?tab=trophies">5</a>');
        $this->newClient()->get('/members/' . $this->userId('Mira') . '/mira?tab=trophies')->assertOk()
            ->assertSee('First words')->assertSee('Wrote a first message.')->assertSee('trophy__badge prefix--blue');
        $this->newClient()->get('/trophies')->assertOk()->assertSee('First words')->assertSee('Requires 1 message')->assertSee('1 member has it');
    }

    public function testCountsReactionsMentionsAndAnAvatar(): void
    {
        $admin = $this->adminClient();
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->createTrophy($admin, ['title' => 'Liked', 'min_reactions' => '1']);
        $this->createTrophy($admin, ['title' => 'Well known', 'min_mentions' => '2']);
        $this->createTrophy($admin, ['title' => 'Face', 'needs_avatar' => '1']);
        $this->award();
        $admin->get('/admin/trophies')->assertOk();
        $this->newClient()->get('/trophies')->assertSee('Requires 1 reaction received')->assertSee('Requires mentioned 2 times')->assertSee('Requires an avatar');

        $thread = $this->startThread($mira, 'Hello', 'First');
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);
        // One that lowers the score is nothing to be rewarded for; mentions in quotes and of oneself count for nothing.
        static::$db->update('reactions', ['score' => -1], ['id' => 1]);
        static::$db->insert('post_reactions', ['post_id' => $post, 'user_id' => $this->userId('Jonas'), 'reaction_id' => 1, 'post_user_id' => $this->userId('Mira'), 'created_at' => $this->clock->timestamp()], idColumn: null);
        $this->app()->container->get(\Inferno\Admin\Maintenance::class)->rebuildMembers();
        $this->reply($jonas, $thread, 'What does @Mira say?');
        $this->reply($mira, $thread, 'I, @Mira, say nothing.');
        self::assertSame(1, (int) $this->scalar("SELECT mention_count FROM users WHERE username = 'Mira'"));
        self::assertSame(0, $this->award());

        // Also for a member who wants no alerts of it.
        $mira->post('/account/notifications', ['email_frequency' => 'instant', 'alerts' => []]);
        $this->reply($jonas, $thread, 'And now, @Mira?');
        static::$db->update('reactions', ['score' => 1], ['id' => 1]);
        $this->app()->container->get(\Inferno\Admin\Maintenance::class)->rebuildMembers();
        static::$db->update('users', ['avatar_version' => 1], ['username' => 'Jonas']);
        self::assertSame(3, $this->award());
        self::assertSame(['Face Jonas', 'Liked Mira', 'Well known Mira'], array_map(static fn (array $row): string => $row['title'] . ' ' . $row['username'], static::$db->select(
            'SELECT t.title, u.username FROM user_trophies ut INNER JOIN trophies t ON t.id = ut.trophy_id INNER JOIN users u ON u.id = ut.user_id ORDER BY t.title',
        )));
    }

    public function testANewTrophyRecognisesPastMeritsWithoutAlerts(): void
    {
        $mira = $this->memberClient('Mira');
        $this->startThread($mira, 'Before the trophy existed');
        $this->createTrophy($this->adminClient(), ['title' => 'Contributor', 'points' => '10', 'min_messages' => '1']);

        self::assertSame(1, $this->award());
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'trophy'"), 'Old merits, no alert.');
        self::assertSame(10, (int) $this->scalar("SELECT trophy_points FROM users WHERE username = 'Mira'"));

        $this->startThread($this->memberClient('Jonas'), 'After it');
        self::assertSame(1, $this->award());
        self::assertSame([$this->userId('Jonas')], array_map(intval(...), static::$db->column("SELECT user_id FROM alerts WHERE alert_type = 'trophy'")));
    }

    public function testAllRequirementsMustBeMetAndBannedMembersGetNothing(): void
    {
        $this->createTrophy($this->adminClient(), ['title' => 'Regular', 'min_messages' => '2', 'min_days' => '30']);
        $this->award();
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        foreach ([$mira, $jonas] as $member) {
            $this->startThread($member, 'One');
            $this->startThread($member, 'Two');
        }
        self::assertSame(0, $this->award(), 'Not members for 30 days yet.');
        static::$db->update('users', ['is_banned' => true], ['username' => 'Jonas']);

        $this->clock->advance(Duration::fromSeconds(31 * 86_400));
        self::assertSame(1, $this->award());
        self::assertSame(['Mira'], static::$db->column('SELECT u.username FROM user_trophies ut INNER JOIN users u ON u.id = ut.user_id'));
    }

    public function testChangingOrDeletingATrophyKeepsPointsRight(): void
    {
        $admin = $this->adminClient();
        $this->startThread($this->memberClient('Mira'), 'Hello');
        $trophy = $this->createTrophy($admin, ['title' => 'Started', 'points' => '5', 'min_messages' => '1']);
        $this->award();

        $admin->post("/admin/trophies/{$trophy}/edit", $this->trophyFields(['title' => 'Started', 'points' => '12', 'min_messages' => '1']))->assertRedirect('/admin/trophies');
        self::assertSame(12, (int) $this->scalar("SELECT trophy_points FROM users WHERE username = 'Mira'"));
        $admin->get('/admin/trophies')->assertOk()->assertSee('Started')->assertSee('1 message');

        $admin->post("/admin/trophies/{$trophy}/delete")->assertRedirect('/admin/trophies');
        self::assertSame(0, (int) $this->scalar("SELECT trophy_points FROM users WHERE username = 'Mira'"));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_trophies'));
        self::assertSame(['trophy_create', 'trophy_update', 'trophy_delete'], static::$db->column("SELECT action FROM admin_log WHERE target_type = 'trophy' ORDER BY id"));

        $this->memberClient('Jonas')->get('/admin/trophies')->assertStatus(403);
    }

    public function testPromotionsMoveMembersIntoTheGroupAndOutAgain(): void
    {
        $regulars = $this->group('Regulars');
        static::$db->insertMany('permission_entries', [['group_id' => $regulars, 'node_id' => 0, 'permission' => 'general.view_member_list', 'value' => PermissionValue::Allow->value]]);
        $admin = $this->adminClient();
        $admin->get('/admin/promotions/create')->assertOk()->assertSee('>Regulars</option>')->assertDontSee('>Moderators</option>');
        $admin->post('/admin/promotions/create', ['title' => 'Two messages', 'group_id' => (string) $regulars, 'min_messages' => '2', 'is_active' => '1'])->assertRedirect('/admin/promotions');
        $promotion = (int) $this->scalar('SELECT id FROM promotions');

        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'One');
        self::assertSame(0, $this->promote());
        $this->reply($mira, $thread, 'Two');
        self::assertSame(1, $this->promote());
        self::assertSame([$regulars], $this->secondaryGroups('Mira'));
        $combination = (int) $this->scalar("SELECT permission_combination_id FROM users WHERE username = 'Mira'");
        self::assertSame($this->app()->container->get(PermissionService::class)->combinationIdFor([SystemGroup::Registered->value, $regulars]), $combination);
        self::assertSame(0, $this->promote(), 'Nothing changes on the next run.');

        // A member who falls below the requirements leaves the group again.
        $admin->post('/posts/' . (int) $this->scalar("SELECT id FROM posts WHERE message = 'Two'") . '/delete', ['hard' => '1'])->assertRedirect();
        self::assertSame(1, $this->promote());
        self::assertSame([], $this->secondaryGroups('Mira'));
        $admin->get('/admin/promotions')->assertOk()->assertSee('Two messages')->assertSee('Regulars');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_promotions WHERE promotion_id = ?', [$promotion]));
    }

    public function testWhatAdministratorsDecideByHandStands(): void
    {
        $regulars = $this->group('Regulars');
        $this->app()->container->get(PromotionService::class)->save(null, 'Active members', $regulars, new \Inferno\Trophy\Criteria(messages: 1), true);
        $mira = $this->memberClient('Mira');
        $jonas = $this->memberClient('Jonas');
        $this->startThread($mira, 'Hello');
        $this->promote();
        self::assertSame([$regulars], $this->secondaryGroups('Mira'));

        // Taken out by an administrator: not put back while the promotion still applies.
        $users = $this->app()->container->get(UserRepository::class);
        $users->setGroups($this->userId('Mira'), SystemGroup::Registered->value, []);
        self::assertSame(0, $this->promote());
        self::assertSame([], $this->secondaryGroups('Mira'));

        // Added by an administrator without meeting the requirements: kept.
        $users->setGroups($this->userId('Jonas'), SystemGroup::Registered->value, [$regulars]);
        self::assertSame(0, $this->promote());
        self::assertSame([$regulars], $this->secondaryGroups('Jonas'));
    }

    public function testPromotionsNeverLeadIntoGroupsWithStaffRights(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/promotions/create')->assertOk()->assertSee('There is no group a promotion can lead into yet');
        $admin->post('/admin/promotions/create', ['title' => 'Instant moderator', 'group_id' => (string) SystemGroup::Moderator->value, 'min_messages' => '1', 'is_active' => '1'], ['Referer' => 'http://localhost/admin/promotions/create'])
            ->assertRedirect('/admin/promotions/create');
        $admin->post('/admin/promotions/create', ['title' => 'Everyone', 'group_id' => (string) $this->group('Open'), 'is_active' => '1'], ['Referer' => 'http://localhost/admin/promotions/create'])
            ->assertRedirect('/admin/promotions/create');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM promotions'));

        // A group that gains moderation rights after the promotion was set up is no longer filled.
        $helpers = $this->group('Helpers');
        $admin->post('/admin/promotions/create', ['title' => 'Helpful', 'group_id' => (string) $helpers, 'min_messages' => '1', 'is_active' => '1'])->assertRedirect('/admin/promotions');
        static::$db->insertMany('permission_entries', [['group_id' => $helpers, 'node_id' => 0, 'permission' => 'forum_mod.delete_any', 'value' => PermissionValue::Allow->value]]);
        $this->startThread($this->memberClient('Mira'), 'Hello');
        self::assertSame(0, $this->promote());
        self::assertSame([], $this->secondaryGroups('Mira'));
    }

    public function testPromotionsCanBuildOnTrophyPointsAndDeletingOneTakesItBack(): void
    {
        $regulars = $this->group('Regulars');
        $admin = $this->adminClient();
        $this->createTrophy($admin, ['title' => 'Ten points', 'points' => '10', 'min_messages' => '1']);
        $admin->post('/admin/promotions/create', ['title' => 'Decorated', 'group_id' => (string) $regulars, 'min_trophy_points' => '10', 'is_active' => '1'])->assertRedirect('/admin/promotions');
        $this->startThread($this->memberClient('Mira'), 'Hello');

        // As cron runs them: trophies first, then promotions.
        $this->award();
        self::assertSame(1, $this->promote());
        self::assertSame([$regulars], $this->secondaryGroups('Mira'));

        $admin->post('/admin/promotions/' . (int) $this->scalar('SELECT id FROM promotions') . '/delete')->assertRedirect('/admin/promotions');
        self::assertSame([], $this->secondaryGroups('Mira'));
    }

    public function testLeavingMembersTakeTheirTrophiesAlong(): void
    {
        $mira = $this->memberClient('Mira');
        $this->startThread($mira, 'Hello');
        $this->createTrophy($this->adminClient(), ['title' => 'Hello there', 'points' => '3', 'min_messages' => '1']);
        $this->award();

        $user = $this->app()->container->get(UserRepository::class)->find($this->userId('Mira'));
        self::assertNotNull($user);
        $path = $this->app()->container->get(DataExporter::class)->export($user);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path) === true);
        self::assertSame([['trophy' => 'Hello there', 'points' => 3]], array_map(
            static fn (array $row): array => ['trophy' => $row['trophy'], 'points' => $row['points']],
            json_decode((string) $zip->getFromName('trophies.json'), true),
        ));
        $zip->close();
        unlink($path);

        $this->app()->container->get(AccountEraser::class)->erase($user);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM user_trophies'));
    }

    /**
     * @param array<string, string> $fields
     */
    private function createTrophy(\Inferno\Tests\Support\TestClient $admin, array $fields): int
    {
        $admin->post('/admin/trophies/create', $this->trophyFields($fields))->assertRedirect('/admin/trophies');
        return (int) $this->scalar('SELECT MAX(id) FROM trophies');
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    private function trophyFields(array $fields): array
    {
        return $fields + ['description' => '', 'points' => '0', 'icon' => 'trophy', 'style' => 'orange', 'display_order' => '10', 'is_active' => '1'];
    }

    private function award(): int
    {
        return $this->app()->container->get(TrophyService::class)->award();
    }

    private function promote(): int
    {
        return $this->app()->container->get(PromotionService::class)->run();
    }

    private function group(string $title): int
    {
        return static::$db->insert('user_groups', [
            'title' => $title, 'user_title' => '', 'style' => '', 'display_priority' => 0,
            'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp(),
        ]);
    }

    /**
     * @return list<int>
     */
    private function secondaryGroups(string $username): array
    {
        return $this->app()->container->get(UserRepository::class)->secondaryGroupIds($this->userId($username));
    }

    private function userId(string $username): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$username]);
    }
}
