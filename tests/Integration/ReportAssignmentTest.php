<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Permission\PermissionService;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;

final class ReportAssignmentTest extends ForumTestCase
{
    public function testModeratorsTakeHandOnAndReleaseReports(): void
    {
        $report = $this->reportedPost('Mira writes');
        $moder = $this->moderator('Moder');
        $other = $this->moderator('Other');
        $moderId = $this->userId('Moder');
        $otherId = $this->userId('Other');
        $page = "/mod/reports/{$report}";

        $moder->get($page)->assertOk()->assertSee('Nobody handles this report yet.')->assertSee('Take it')
            ->assertSee('<option value="' . $otherId . '"')->assertSee('<option value="1"')->assertDontSee('<option value="' . $this->userId('Mira') . '"');
        $moder->post("{$page}/assign", ['assignee' => 'me', 'from' => '0'])->assertRedirect($page);
        $moder->get($page)->assertSee('You now handle this report.')->assertSee('Assigned to you')->assertDontSee('Take it')->assertSee('Release');
        self::assertSame([$moderId, $this->clock->timestamp()], array_map(intval(...), array_values($this->row('SELECT assigned_user_id, assigned_at FROM reports WHERE id = ?', [$report]) ?? [])));
        $other->get($page)->assertSee('Assigned to Moder')->assertSee('Take it');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE content_type = 'report'"), 'Taking a report alerts nobody.');

        $moder->post("{$page}/assign", ['assignee' => (string) $otherId, 'from' => (string) $moderId])->assertRedirect($page);
        $moder->get($page)->assertSee('The report was assigned.')->assertSee('Assigned to Other');
        $alert = $this->row("SELECT * FROM alerts WHERE content_type = 'report'");
        self::assertNotNull($alert);
        self::assertSame([$otherId, $moderId, 'report_assigned', $report], [(int) $alert['user_id'], (int) $alert['actor_id'], $alert['alert_type'], (int) $alert['content_id']]);
        $other->get('/alerts')->assertSee('Moder handed you the report on “Mira writes”.');

        $other->post("{$page}/assign", ['assignee' => '0', 'from' => (string) $otherId])->assertRedirect($page);
        $view = $other->get($page)->assertSee('The report is no longer assigned.')->assertSee('Nobody handles this report yet.');
        $view->assertSee('Assigned to Moder')->assertSee('Assigned to Other')->assertSee('Released');
        self::assertSame(
            [['assigned', 'Moder', 'Moder'], ['assigned', 'Other', 'Moder'], ['unassigned', '', 'Other']],
            array_map(static fn (array $row): array => [$row['state_change'], $row['assigned_username'], $row['username']], static::$db->select("SELECT * FROM report_comments WHERE state_change IN ('assigned', 'unassigned') ORDER BY id")),
        );
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE content_type = 'report'"));
    }

    public function testStaleFormsInvalidAssigneesAndClosedReportsChangeNothing(): void
    {
        $report = $this->reportedPost('Mira writes');
        $moder = $this->moderator('Moder');
        $other = $this->moderator('Other');
        $moderId = $this->userId('Moder');
        $page = "/mod/reports/{$report}";
        $back = ['Referer' => "http://localhost{$page}"];

        $moder->post("{$page}/assign", ['assignee' => 'me', 'from' => '0'])->assertRedirect($page);
        // Other loaded the page before Moder took the report.
        $other->post("{$page}/assign", ['assignee' => 'me', 'from' => '0'])->assertRedirect($page);
        $other->get($page)->assertSee('Someone else changed who handles this report in the meantime.')->assertSee('Assigned to Moder');
        self::assertSame($moderId, (int) $this->scalar('SELECT assigned_user_id FROM reports WHERE id = ?', [$report]));

        // Only those who may handle this report can be handed it.
        $mira = $this->userId('Mira');
        $other->post("{$page}/assign", ['assignee' => (string) $mira, 'from' => (string) $moderId], $back)->assertRedirect($page);
        $other->get($page)->assertSee('This member cannot handle this report.');
        $blind = $this->handlerWithout(self::GENERAL, 'Blind');
        $other->get($page)->assertDontSee('<option value="' . $blind . '"');
        $other->post("{$page}/assign", ['assignee' => (string) $blind, 'from' => (string) $moderId], $back)->assertRedirect($page);
        $other->post("{$page}/assign", ['assignee' => '999', 'from' => (string) $moderId], $back)->assertRedirect($page);
        static::$db->update('users', ['is_banned' => 1], ['id' => $this->userId('Other')]);
        $moder->post("{$page}/assign", ['assignee' => (string) $this->userId('Other'), 'from' => (string) $moderId], $back)->assertRedirect($page);
        self::assertSame($moderId, (int) $this->scalar('SELECT assigned_user_id FROM reports WHERE id = ?', [$report]));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM report_comments WHERE state_change = 'assigned'"));

        // Members and moderators without the right to handle reports are kept out.
        $this->memberClient('Jonas2')->post("{$page}/assign", ['assignee' => 'me'])->assertStatus(403);

        // Closed reports keep whoever handled them, and offer no changes.
        $moder->post($page, ['state' => 'resolved', 'comment' => 'Done'])->assertRedirect('/mod/reports');
        $moder->get($page)->assertSee('Assigned to you')->assertDontSee('Take it')->assertDontSee('Release');
        $moder->post("{$page}/assign", ['assignee' => '0', 'from' => (string) $moderId])->assertRedirect($page);
        self::assertSame($moderId, (int) $this->scalar('SELECT assigned_user_id FROM reports WHERE id = ?', [$report]));
    }

    public function testFiltersCountsAndTheDashboardShowWhoHandlesWhat(): void
    {
        $first = $this->reportedPost('First report');
        $second = $this->reportedPost('Second report', 'Mira2', 'Jonas2');
        $moder = $this->moderator('Moder');
        $other = $this->moderator('Other');
        $moder->post("/mod/reports/{$first}/assign", ['assignee' => 'me', 'from' => '0'])->assertRedirect();

        $list = $moder->get('/mod/reports')->assertOk()->assertSee('First report')->assertSee('Second report');
        self::assertSame(['Open 2', 'Assigned to me 1', 'Unassigned 1', 'Resolved', 'Rejected'], $this->tabs($list->body()));
        self::assertSame(1, substr_count($list->body(), 'data-assignee'));
        $moder->get('/mod/reports?filter=mine')->assertSee('First report')->assertDontSee('Second report')->assertSee('Assigned to you');
        $moder->get('/mod/reports?filter=unassigned')->assertSee('Second report')->assertDontSee('First report');
        $other->get('/mod/reports?filter=mine')->assertSee('No open report is assigned to you.');
        $other->get('/mod/reports')->assertSee('Assigned to Moder');
        $moder->get('/mod')->assertSee('Assigned to me (1)')->assertSee('First report');
        $other->get('/mod')->assertDontSee('Assigned to me (');

        $moder->post("/mod/reports/{$second}", ['state' => 'rejected', 'comment' => ''])->assertRedirect('/mod/reports');
        $moder->get('/mod/reports?filter=rejected')->assertSee('Second report')->assertDontSee('First report');
        $moder->get('/mod/reports?filter=resolved')->assertSee('No resolved reports yet.');
        self::assertSame(['Open 1', 'Assigned to me 1', 'Unassigned', 'Resolved', 'Rejected'], $this->tabs($moder->get('/mod/reports?filter=nonsense')->body()));
        $this->adminClient()->get('/admin')->assertSee('href="/mod/reports"');
        $this->memberClient('Outsider')->get('/mod/reports')->assertStatus(403);
    }

    /** A thread by a new member, reported by another; returns the report's id. */
    private function reportedPost(string $title, string $author = 'Mira', string $reporter = 'Jonas'): int
    {
        $thread = $this->startThread($this->memberClient($author), $title);
        $post = (int) $this->scalar('SELECT first_post_id FROM threads WHERE id = ?', [$thread]);
        $this->memberClient($reporter)->post("/posts/{$post}/report", ['reason' => "About {$title}"])->assertRedirect();
        return (int) $this->scalar("SELECT id FROM reports WHERE content_type = 'post' AND content_id = ?", [$post]);
    }

    private function moderator(string $name): TestClient
    {
        $password = 'Member-pass-' . strlen($name) . '-x';
        $this->createMember($name, $password, SystemGroup::Moderator->value);
        $client = $this->newClient();
        $client->login($name, $password)->assertRedirect('/');
        return $client;
    }

    /** A member who may handle reports, but not read the given forum; returns their id. */
    private function handlerWithout(int $node, string $name): int
    {
        $member = $this->createMember($name);
        $group = static::$db->insert('user_groups', ['title' => "{$name} group", 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        static::$db->insert('permission_entries', ['group_id' => $group, 'node_id' => 0, 'permission' => 'moderation.reports', 'value' => 1], idColumn: null);
        static::$db->insert('permission_entries', ['group_id' => $group, 'node_id' => $node, 'permission' => 'forum.view', 'value' => 3], idColumn: null);
        static::$db->insert('user_group_members', ['user_id' => $member->id, 'group_id' => $group], idColumn: null);
        $combination = $this->app()->container->get(PermissionService::class)->combinationIdFor([SystemGroup::Registered->value, $group]);
        static::$db->update('users', ['permission_combination_id' => $combination], ['id' => $member->id]);
        return $member->id;
    }

    private function userId(string $name): int
    {
        return (int) $this->scalar('SELECT id FROM users WHERE username = ?', [$name]);
    }

    /**
     * The tabs of the reports page with their counts.
     *
     * @return list<string>
     */
    private function tabs(string $body): array
    {
        preg_match_all('~<a class="tabs__link"[^>]*>(.*?)</a>~s', $body, $links);
        return array_map(static fn (string $link): string => trim((string) preg_replace('/\s+/', ' ', strip_tags($link))), $links[1]);
    }
}
