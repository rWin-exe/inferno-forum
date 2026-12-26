<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Cache\Cache;
use Inferno\Console\Commands\CronCommand;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Http\Request;
use Inferno\Kernel\Environment;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Support\PhpFile;
use Inferno\System\Check;
use Inferno\System\Reach;
use Inferno\System\SystemCheck;
use Inferno\Tests\Support\BoardDirectory;
use Inferno\Tests\Support\TestClient;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Time\Duration;

/**
 * The system status in the Admin control panel: what it reports about
 * background work, and who may see it.
 */
final class SystemStatusTest extends ForumTestCase
{
    public function testMaintenanceAndTheQueueAreReported(): void
    {
        $admin = $this->adminClient();
        $page = $admin->get('/admin/system')->assertOk();
        $page->assertSee('System status')->assertSee('Maintenance (cron)')->assertSee('Has never run');
        $page->assertSee('Not sent: written to storage/mail')->assertSee('Nothing waiting');

        $output = fopen('php://memory', 'w+');
        self::assertSame(0, $this->app()->container->get(CronCommand::class)->run(new Input([], false), new Output($output)));
        self::assertSame((string) $this->clock->timestamp(), $this->scalar("SELECT value FROM system_state WHERE name = 'cron.finished_at'"));
        $this->clock->advance(Duration::fromMinutes(5));
        $admin->get('/admin/system')->assertOk()->assertSee('Last run 5 minutes ago')->assertDontSee('Has never run');

        // A job that should have run long ago, and one that gave up.
        $now = $this->clock->timestamp();
        static::$db->insertMany('jobs', [
            ['queue' => 'default', 'job_type' => 'mail', 'payload' => '{}', 'attempts' => 0, 'available_at' => $now - 3600, 'reserved_at' => 0, 'failed_at' => 0, 'created_at' => $now - 3600],
            ['queue' => 'default', 'job_type' => 'mail', 'payload' => '{}', 'attempts' => 5, 'available_at' => $now, 'reserved_at' => 0, 'failed_at' => $now, 'created_at' => $now - 7200],
        ]);
        $admin->get('/admin/system')->assertOk()->assertSee('1 job waiting, the oldest due 1 hour ago')->assertSee('1 job gave up after several attempts');

        // Two hours without maintenance: worth a warning.
        $this->clock->advance(Duration::fromHours(2));
        $this->confirmAgain($admin);
        $admin->get('/admin/system')->assertOk()->assertSee('have it run every 5 to 15 minutes');
    }

    public function testInTheContainerImageCronRunsByItself(): void
    {
        // The image's entrypoint runs bin/inferno cron and passes these on to PHP-FPM.
        putenv('INFERNO_CRON=on');
        putenv('INFERNO_CRON_INTERVAL=120');
        try {
            $page = $this->adminClient()->get('/admin/system')->assertOk()->assertSee('Has never run');
            $page->assertSee('The container runs it every 2 minutes and logs why a run fails')->assertDontSee('have it run every 5 to 15 minutes')->assertDontSee('id="cron-address"');
            putenv('INFERNO_CRON=off');
            $this->adminClient()->get('/admin/system')->assertOk()->assertSee('have it run every 5 to 15 minutes')->assertSee('id="cron-address"')->assertDontSee('The container runs it');
        } finally {
            putenv('INFERNO_CRON');
            putenv('INFERNO_CRON_INTERVAL');
        }
    }

    public function testTheDashboardSummarisesItForFullAdministrators(): void
    {
        $dashboard = $this->adminClient()->get('/admin')->assertOk();
        $dashboard->assertSee('/admin/system"')->assertSee('fixing');
        $dashboard->assertDontSee('Storage writable');

        $german = $this->adminClient();
        $german->post('/language', ['locale' => 'de']);
        $german->get('/admin/system')->assertOk()->assertSee('Systemstatus')->assertSee('Ist noch nie gelaufen');
    }

    public function testOnlyFullAdministratorsSeeIt(): void
    {
        $helper = $this->createMember('Helper', 'Member-pass-6-x');
        $group = static::$db->insert('user_groups', ['title' => 'Tool helpers', 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => true, 'created_at' => $this->clock->timestamp()]);
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries($group, 0, ['admin.access' => PermissionValue::Allow, 'admin.tools' => PermissionValue::Allow]);
        $this->app()->container->get(UserRepository::class)->setGroups($helper->id, SystemGroup::Registered->value, [$group]);
        $permissions->rebuildAll();
        $client = $this->newClient();
        $client->login('Helper', 'Member-pass-6-x');

        $client->get('/admin/system')->assertStatus(403);
        $dashboard = $client->get('/admin')->assertOk();
        $dashboard->assertDontSee('/admin/system"')->assertDontSee('/admin/webhooks"')->assertDontSee('/admin/api-keys"');
        $this->memberClient('Mira')->get('/admin/system')->assertStatus(403);
    }

    public function testItSaysWhenMariaDbHasLittleMemoryForTheSearchIndex(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/system')->assertOk()->assertDontSee('Memory of the database');
        $this->app()->container->get(Cache::class)->set('system.table_sizes', ['posts' => 900 * 1024 ** 4, 'search_index' => 600 * 1024 ** 4]);
        $page = $admin->get('/admin/system')->assertOk();
        if (static::$db->driver() === 'mysql') {
            $page->assertSee('Memory of the database')->assertSee('for all tables; the search index alone has 600')->assertSee('innodb_buffer_pool_size');
        } else {
            $page->assertDontSee('Memory of the database');
        }
    }

    /** PHP on Windows reports any file that can be written as open to everyone, whatever its access list says. */
    public function testItSaysWhenEveryoneCanReadTheSettingsWhereThatCanBeTold(): void
    {
        $file = sys_get_temp_dir() . '/inferno-test-settings-' . bin2hex(random_bytes(6)) . '.php';
        PhpFile::write($file, [], 0o640);
        putenv('INFERNO_LOCAL_CONFIG=' . $file);
        $found = function (): string {
            $app = $this->app();
            $app->container->instance(Environment::class, Environment::Production);
            $groups = $app->container->get(SystemCheck::class)->run(Request::create('GET', '/admin/system'), quick: true);
            return implode("\n", array_map(static fn (Check $check): string => $check->label . ': ' . $check->detail, array_merge(...array_values($groups))));
        };
        $windows = PHP_OS_FAMILY === 'Windows';
        try {
            self::assertStringNotContainsString('Every user of this server can read', $found());
            self::assertSame(!$windows, str_contains($found(), 'Configuration file: Protected'), 'Claimed only where it was checked.');
            chmod($file, 0o644);
            self::assertSame(!$windows, str_contains($found(), 'Configuration file: Every user of this server can read'));
        } finally {
            putenv('INFERNO_LOCAL_CONFIG');
            unlink($file);
        }
    }

    /** On a hosting package the whole board may lie in the website; then somebody has to look whether that shows. */
    public function testItSaysWhetherPrivateFilesCanBeFetched(): void
    {
        $page = fn (array $server): string => $this->app()->handle(Request::create('GET', BoardDirectory::path() . '/admin/system', headers: ['Host' => 'localhost'], cookies: $this->cookiesOf($this->adminClient()), server: $server))->content;
        // public/ is all this web server knows of the board.
        self::assertStringNotContainsString('Private files', $page(['SCRIPT_NAME' => '/index.php']));
        // It knows more here, but cannot be asked.
        $whole = ['SCRIPT_NAME' => '/public/index.php', 'SERVER_ADDR' => '127.0.0.1', 'SERVER_PORT' => '1'];
        self::assertStringContainsString('See for yourself: http://localhost/storage/ must not show', $page($whole));

        // What was found is kept for a while, also for the dashboard.
        foreach ([[Reach::Hidden, 'cannot be fetched from the web'], [Reach::Exposed, 'Anyone can fetch settings, database and logs']] as [$found, $text]) {
            $this->cache->set('system.private_files', $found->name);
            self::assertStringContainsString($text, $page($whole));
        }
    }

    /** @return array<string, string> */
    private function cookiesOf(TestClient $client): array
    {
        $cookies = [];
        foreach ($client->cookies as $name => $value) {
            $cookies[$name . (BoardDirectory::path() === '' ? '' : '_' . hash('xxh32', BoardDirectory::path()))] = $value;
        }
        return $cookies;
    }
}
