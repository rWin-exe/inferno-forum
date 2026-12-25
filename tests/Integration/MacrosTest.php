<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Forum\PrefixRepository;
use Inferno\Forum\PrefixStyle;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;

/**
 * Moderation macros: written by administrators, run by moderators on one
 * thread or several, step by step with their own rights, all or nothing.
 */
final class MacrosTest extends ForumTestCase
{
    private const int SHOWCASE = 6;

    public function testAnAdministratorWritesAMacroAndAModeratorRunsItOnAThread(): void
    {
        $solved = $this->app()->container->get(PrefixRepository::class)->save(null, 'Solved', PrefixStyle::Green, 0, [self::GENERAL, self::SHOWCASE]);
        $admin = $this->adminClient();
        $admin->get('/admin/macros/create')->assertOk()->assertSee('name="move_to"');
        $admin->post('/admin/macros/create', [
            'title' => 'Close as solved',
            'description' => 'For answered questions',
            'move_to' => (string) self::SHOWCASE,
            'prefix' => (string) $solved,
            'tags' => 'solved, archive',
            'sticky' => '',
            'reply' => "Thanks {member}! Closing “{thread}” in {forum}. — {moderator}",
            'locked' => '1',
        ])->assertRedirect('/admin/macros');
        $admin->get('/admin/macros')->assertSee('Close as solved')->assertSee('Move to Showcase')->assertSee('Prefix: Solved')
            ->assertSee('Add tags: solved, archive')->assertSee('Every forum');

        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Help with *stars* @Admin', 'How do I do this?');
        $moderator = $this->moderator('Ken');
        $moderator->follow($moderator->get("/threads/{$thread}"))->assertSee("/threads/{$thread}/macros");
        $moderator->get("/threads/{$thread}/macros")->assertOk()->assertSee('Close as solved')->assertSee('For answered questions');
        $macro = (int) $this->scalar("SELECT id FROM mod_macros WHERE title = 'Close as solved'");

        $moderator->follow($moderator->post("/threads/{$thread}/macros/{$macro}")->assertRedirect("/threads/{$thread}/"))->assertSee('“Close as solved” is done.');
        $row = $this->thread($thread);
        self::assertSame([self::SHOWCASE, $solved, 1], [(int) $row['node_id'], (int) $row['prefix_id'], (int) $row['is_locked']]);
        self::assertSame(['archive', 'solved'], static::$db->column('SELECT t.name FROM thread_tags tt INNER JOIN tags t ON t.id = tt.tag_id WHERE tt.thread_id = ? ORDER BY t.name', [$thread]));

        // The reply came before the lock, in Ken's name, with the title shown as it was written.
        $reply = $this->row('SELECT username, message, message_html FROM posts WHERE thread_id = ? ORDER BY position DESC', [$thread]) ?? [];
        self::assertSame('Ken', $reply['username']);
        self::assertSame('Thanks Mira! Closing “Help with \\*stars\\* \\@Admin” in Showcase. — Ken', $reply['message']);
        self::assertStringContainsString('Help with *stars* @Admin', (string) $reply['message_html']);
        self::assertStringNotContainsString('<em>', (string) $reply['message_html']);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM alerts WHERE alert_type = 'mention'"));

        // Each step is logged as if done by hand, and the run as well.
        $actions = static::$db->column('SELECT action FROM moderation_log WHERE content_id = ? AND content_type = ? ORDER BY id', [$thread, 'thread']);
        self::assertSame(['thread_move', 'thread_prefix', 'thread_tags', 'thread_lock', 'thread_macro'], $actions);
        $moderator->get('/mod/log')->assertSee('Ran a macro')->assertSee('Macro: Close as solved');
    }

    public function testNothingHappensWhenOneStepIsNotAllowed(): void
    {
        $admin = $this->adminClient();
        $this->macro($admin, ['title' => 'Archive', 'move_to' => (string) self::SHOWCASE, 'locked' => '1']);
        $this->macro($admin, ['title' => 'Showcase only', 'locked' => '1', 'node_ids' => [self::SHOWCASE]]);
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'An old question', 'Still relevant?');

        // Who may lock threads here but not move them.
        $helper = $this->memberClient('Ken');
        $ken = (int) $this->scalar("SELECT id FROM users WHERE username = 'Ken'");
        $group = static::$db->insert('user_groups', ['title' => 'Lockers', 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => false, 'created_at' => $this->clock->timestamp()]);
        $this->app()->container->get(UserRepository::class)->setGroups($ken, SystemGroup::Registered->value, [$group]);
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries($group, self::GENERAL, ['forum_mod.lock' => PermissionValue::Allow]);
        $permissions->rebuildAll();

        $page = $helper->get("/threads/{$thread}/macros")->assertOk()->assertSee('Archive');
        $page->assertDontSee('Showcase only');
        $archive = (int) $this->scalar("SELECT id FROM mod_macros WHERE title = 'Archive'");
        $helper->follow($helper->post("/threads/{$thread}/macros/{$archive}")->assertRedirect("/threads/{$thread}/"))->assertSee('“Archive” did not run: Moving: ');
        $row = $this->thread($thread);
        self::assertSame([self::GENERAL, 0], [(int) $row['node_id'], (int) $row['is_locked']], 'Nothing changed: the lock was not kept either.');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM moderation_log WHERE action IN ('thread_lock', 'thread_macro')"));

        // A macro for another forum does not run here; members run none.
        $other = (int) $this->scalar("SELECT id FROM mod_macros WHERE title = 'Showcase only'");
        $helper->follow($helper->post("/threads/{$thread}/macros/{$other}")->assertRedirect())->assertSee('This macro is not offered here.');
        $mira->get("/threads/{$thread}/macros")->assertStatus(403);
        $mira->post("/threads/{$thread}/macros/{$archive}")->assertStatus(403);
    }

    public function testAMacroAnswersASuggestionWithAStatus(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/macros/create')->assertOk()->assertSee('name="status"')->assertDontSee('value="duplicate"');
        $this->macro($admin, ['title' => 'On the list', 'status' => 'planned', 'reply' => 'Good idea, {member}!']);
        $macro = (int) $this->scalar("SELECT id FROM mod_macros WHERE title = 'On the list'");
        $mira = $this->memberClient('Mira');
        $idea = $this->startThread($mira, 'Dark mode', 'Please.', self::SUGGESTIONS);
        $this->pass();
        $plain = $this->startThread($mira, 'Hello there', 'Just saying hello.');

        $ken = $this->moderator('Ken');
        $ken->get("/threads/{$idea}/macros")->assertOk()->assertSee('Set the status to “Planned”');
        $ken->follow($ken->post("/threads/{$idea}/macros/{$macro}"))->assertSee('“On the list” is done.')->assertSee('Good idea, Mira!');
        self::assertSame('planned', $this->thread($idea)['suggestion_status']);
        self::assertSame(['suggestion_status', 'thread_macro'], static::$db->column('SELECT action FROM moderation_log WHERE content_id = ? ORDER BY id', [$idea]));

        // Only a suggestion has a status: nothing happens to the others, not even the reply.
        $ken->follow($ken->post("/threads/{$plain}/macros/{$macro}"))->assertSee('“On the list” did not run: Status: Only suggestions have a status.');
        self::assertSame([0, ''], [(int) $this->thread($plain)['reply_count'], $this->thread($plain)['suggestion_status']]);
    }

    public function testAMacroRunsOnSeveralSelectedThreads(): void
    {
        $admin = $this->adminClient();
        $this->macro($admin, ['title' => 'Pin and lock', 'sticky' => '1', 'locked' => '1']);
        $mira = $this->memberClient('Mira');
        $threads = [];
        foreach (['First rule', 'Second rule', 'Third rule'] as $title) {
            $this->pass();
            $threads[] = $this->startThread($mira, $title, 'Please read.');
        }
        $macro = (int) $this->scalar("SELECT id FROM mod_macros WHERE title = 'Pin and lock'");
        $admin->follow($admin->get('/forums/' . self::GENERAL))->assertSee('<optgroup label="Macros">')->assertSee('value="macro-' . $macro . '"');

        $forum = '/forums/' . self::GENERAL . '/general-discussion';
        $admin->follow($admin->post('/mod/threads', ['ids' => $threads, 'action' => 'macro-' . $macro, 'return' => $forum])->assertRedirect($forum))
            ->assertSee('“Pin and lock” ran on 3 threads.');
        foreach ($threads as $thread) {
            self::assertSame([1, 1], [(int) $this->thread($thread)['is_sticky'], (int) $this->thread($thread)['is_locked']]);
        }
        // Members cannot run it on threads.
        $mira->post('/mod/threads', ['ids' => $threads, 'action' => 'macro-' . $macro])->assertStatus(403);
    }

    public function testMacrosNeedAStepAndAdministratorsWhoManageForums(): void
    {
        $admin = $this->adminClient();
        $admin->post('/admin/macros/create', ['title' => 'Does nothing'])->assertRedirect('/admin/macros/create');
        $admin->get('/admin/macros/create')->assertSee('Choose at least one step.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mod_macros'));
        $this->macro($admin, ['title' => 'Lock it', 'locked' => '1']);
        $id = (int) $this->scalar('SELECT id FROM mod_macros');
        $admin->post("/admin/macros/{$id}/edit", ['title' => 'Lock it now', 'locked' => '1', 'sticky' => '0'])->assertRedirect('/admin/macros');
        self::assertSame('Lock it now', $this->scalar('SELECT title FROM mod_macros WHERE id = ?', [$id]));
        self::assertSame(['macro_create', 'macro_update'], static::$db->column("SELECT action FROM admin_log WHERE action LIKE 'macro_%' ORDER BY id"));
        $this->moderator('Ken')->get('/admin/macros')->assertStatus(403);
        $admin->post("/admin/macros/{$id}/delete")->assertRedirect('/admin/macros');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mod_macros'));
    }

    /**
     * @param array<string, string|list<int>> $fields
     */
    private function macro(TestClient $admin, array $fields): void
    {
        $admin->post('/admin/macros/create', $fields)->assertRedirect('/admin/macros');
    }

    private function moderator(string $name): TestClient
    {
        $this->createMember($name, 'Member-pass-' . strlen($name) . '-x', SystemGroup::Moderator->value);
        $client = $this->newClient();
        $client->login($name, 'Member-pass-' . strlen($name) . '-x')->assertRedirect('/');
        return $client;
    }
}
