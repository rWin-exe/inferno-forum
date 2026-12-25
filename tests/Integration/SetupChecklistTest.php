<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Backup\BackupWriter;
use Inferno\Console\Commands\CronCommand;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\System\SystemState;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;

/**
 * The setup checklist on the dashboard of a new board: steps tick themselves
 * once they are done, some can be ticked by hand, and it can be closed.
 */
final class SetupChecklistTest extends ForumTestCase
{
    public function testEveryStepTicksItselfOnceItIsDone(): void
    {
        $admin = $this->adminClient();
        $page = $admin->get('/admin')->assertOk()->assertSee('Set up your board')->assertSee('0 of 8 steps done.');
        self::assertSame(8, substr_count($page->body(), 'class="setup-step"'));
        $page->assertSee('<a href="/admin/system#mail">Send a test e-mail</a>')->assertSee('Rename the ones the board came with');

        $admin->post('/admin/nodes/create', [
            'title' => 'Garden corner', 'description' => '', 'node_type' => 'forum', 'parent_id' => '1', 'display_order' => '90', 'icon' => '', 'link_url' => '',
            'forum_mode' => 'discussions', 'default_sort' => 'last_post', 'allow_posting' => '1', 'count_messages' => '1',
        ])->assertRedirect();
        $this->assertDone($admin, 1, 'Arrange the forums');
        // What a done step was about is said no longer.
        $admin->get('/admin')->assertDontSee('Rename the ones the board came with');

        $admin->post('/admin/nodes/5/permissions', ['group' => 2, 'perm' => ['forum.view' => 3]])->assertRedirect();
        $this->assertDone($admin, 2, 'Check the permissions');

        $admin->post('/admin/appearance/theme', ['accent' => '#2f6fdb', 'tone' => 'warm', 'corners' => 'standard', 'default_theme' => 'auto'])->assertRedirect();
        $this->assertDone($admin, 3, 'Give the board its look');

        // Terms alone are not the privacy policy.
        $admin->post('/admin/legal/terms', ['terms_body' => 'Be kind.', 'require_acceptance' => ''])->assertRedirect();
        $admin->get('/admin')->assertSee('3 of 8 steps done.');
        $admin->post('/admin/legal/privacy', ['privacy_body' => 'We keep little.', 'require_acceptance' => ''])->assertRedirect();
        $this->assertDone($admin, 4, 'Publish a privacy policy');

        // A draft, or a page nothing links to, does not tell anybody who runs the board.
        $legal = ['slug' => 'legal-notice', 'title' => 'Legal notice', 'message' => 'Jane Doe', 'audience' => 'everyone', 'placement' => 'footer', 'display_order' => '0', 'locale' => 'en'];
        $admin->post('/admin/pages/create', $legal)->assertRedirect();
        $id = (int) $this->scalar('SELECT MAX(id) FROM pages');
        $admin->post("/admin/pages/{$id}/edit", ['published' => '1', 'placement' => 'none'] + $legal)->assertRedirect();
        $admin->get('/admin')->assertSee('4 of 8 steps done.');
        $admin->post("/admin/pages/{$id}/edit", ['published' => '1'] + $legal)->assertRedirect();
        $this->assertDone($admin, 5, 'Add a legal notice');

        $admin->post('/admin/system/test-mail')->assertRedirect();
        $this->assertDone($admin, 6, 'Send a test e-mail');

        // Running the tasks by hand does not mean that cron is set up.
        $admin->post('/admin/system/tasks', ['task' => 'all'])->assertRedirect();
        $admin->get('/admin')->assertSee('6 of 8 steps done.');
        $output = fopen('php://memory', 'w+');
        self::assertNotFalse($output);
        self::assertSame(0, $this->app()->container->get(CronCommand::class)->run(new Input([], false), new Output($output)));
        $this->assertDone($admin, 7, 'Schedule the maintenance');

        $this->app()->container->get(SystemState::class)->set(BackupWriter::STATE, '{"at":1800000000,"size":1000}');
        $this->assertDone($admin, 8, 'Make a first backup');
        $admin->get('/admin')->assertSee('Your board is set up: you can close this list.')->assertDontSee('Tick off');

        $admin->post('/admin/setup/close')->assertRedirect('/admin');
        $admin->get('/admin')->assertSee('The list is closed.')->assertDontSee('8 of 8');
    }

    public function testAStepCanBeTickedByHandWhereTheBoardCannotKnow(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin')->assertSee('aria-label="Tick off: Arrange the forums"')->assertDontSee('Tick off: Send a test e-mail')->assertSee('Tick off: Schedule the maintenance');

        $admin->post('/admin/setup/steps/forums', ['done' => '1'])->assertRedirect('/admin');
        $admin->get('/admin')->assertSee('Ticked off: Arrange the forums')->assertSee('1 of 8 steps done.')->assertSee('Ticked by hand')->assertSee('aria-label="Open again: Arrange the forums"');
        $admin->post('/admin/setup/steps/forums', ['done' => '0'])->assertRedirect('/admin');
        $admin->get('/admin')->assertSee('To do again: Arrange the forums')->assertSee('0 of 8 steps done.');

        // This one the board knows better, and there is no such step as the other.
        foreach (['mail', 'anything'] as $step) {
            $admin->post('/admin/setup/steps/' . $step, ['done' => '1'])->assertStatus(404);
        }

        $state = $this->app()->container->get(SystemState::class);
        $state->set(SystemState::MAIL_ACCEPTED_AT, '1800000000');
        foreach (['forums', 'permissions', 'look', 'privacy', 'notice', 'cron', 'backup'] as $step) {
            $admin->post('/admin/setup/steps/' . $step, ['done' => '1'])->assertRedirect('/admin');
        }
        $admin->get('/admin')->assertSee('That was the last step. Your board is set up.')->assertSee('8 of 8 steps done.');
    }

    public function testTheListCanBeClosedAndOpenedAgain(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/system')->assertOk()->assertDontSee('Open the list');
        $admin->post('/admin/setup/close')->assertRedirect('/admin');
        $admin->get('/admin')->assertOk()->assertSee('You can open it again under System status.')->assertDontSee('steps done.');
        // Closed for every administrator, also after signing in again.
        $this->adminClient()->get('/admin')->assertDontSee('steps done.');

        $admin->get('/admin/system')->assertSee('Open the list');
        $admin->post('/admin/setup/open')->assertRedirect('/admin');
        $admin->get('/admin')->assertSee('0 of 8 steps done.');

        $german = $this->adminClient();
        $german->post('/language', ['locale' => 'de']);
        $german->get('/admin')->assertOk()->assertSee('Dein Forum einrichten')->assertSee('0 von 8 Schritten erledigt.')->assertSee('Impressum anlegen');
    }

    public function testOnlyFullAdministratorsSeeAndChangeIt(): void
    {
        $helper = $this->createMember('Helper', 'Member-pass-6-x');
        $group = static::$db->insert('user_groups', ['title' => 'Helpers', 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => true, 'created_at' => $this->clock->timestamp()]);
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries($group, 0, ['admin.access' => PermissionValue::Allow, 'admin.settings' => PermissionValue::Allow]);
        $this->app()->container->get(UserRepository::class)->setGroups($helper->id, SystemGroup::Registered->value, [$group]);
        $permissions->rebuildAll();
        $client = $this->newClient();
        $client->login('Helper', 'Member-pass-6-x');

        $client->get('/admin')->assertOk()->assertDontSee('Set up your board');
        foreach (['/admin/setup/steps/forums', '/admin/setup/close', '/admin/setup/open'] as $path) {
            $client->post($path, ['done' => '1'])->assertStatus(403);
        }
        self::assertCount(0, static::$db->select("SELECT name FROM system_state WHERE name LIKE 'setup.%'"));
    }

    private function assertDone(TestClient $admin, int $count, string $step): void
    {
        $page = $admin->get('/admin')->assertOk()->assertSee("{$count} of 8 steps done.");
        self::assertSame($count, substr_count($page->body(), 'class="setup-step setup-step--done"'));
        self::assertMatchesRegularExpression('~Done:</span> <a href="[^"]+">' . preg_quote($step, '~') . '</a>~', $page->body());
    }
}
