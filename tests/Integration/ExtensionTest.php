<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Closure;
use Inferno\Console\Commands\CronCommand;
use Inferno\Console\Commands\ExtensionCommand;
use Inferno\Console\ConsoleApplication;
use Inferno\Console\Input;
use Inferno\Console\Output;
use Inferno\Database\Schema\Schema;
use Inferno\Event\PostCreated;
use Inferno\Event\PostEdited;
use Inferno\Event\PostSubmitting;
use Inferno\Event\ThreadCreated;
use Inferno\Extension\ExtensionException;
use Inferno\Extension\ExtensionManager;
use Inferno\Extension\ExtensionRegistry;
use Inferno\Extension\ExtensionState;
use Inferno\Extension\ExtensionStore;
use Inferno\Permission\PermissionService;
use Inferno\Permission\PermissionValue;
use Inferno\Tests\Support\ExtensionFixtures;
use Inferno\Tests\Support\RecordedEvents;
use Inferno\User\SystemGroup;
use Inferno\User\UserRepository;
use Time\Duration;

/**
 * Extensions on a real board: installing them from the Admin control panel
 * and the command line, what they add to its pages, the events they hear,
 * and what happens when one is broken, needs another, clashes with another
 * or is updated. The example extension (examples/extensions) is the one
 * installed; the others are written by the tests.
 */
final class ExtensionTest extends ForumTestCase
{
    // Installing runs migrations, and MySQL commits schema changes on its own.
    protected static bool $transactional = false;

    private const string WALL = 'example/welcome-wall';
    /** The tables extensions in these tests create, dropped after each test. */
    private const array TABLES = ['example_welcome_wall', 'example_welcome_wall_notes'];

    private static string $root = '';
    private static bool $safeMode = false;

    public static function setUpBeforeClass(): void
    {
        self::$root = ExtensionFixtures::directory();
        parent::setUpBeforeClass();
    }

    public static function tearDownAfterClass(): void
    {
        ExtensionFixtures::remove(self::$root);
        parent::tearDownAfterClass();
    }

    protected static function config(): array
    {
        return ['extensions' => ['path' => self::$root, 'safe_mode' => self::$safeMode]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        ExtensionFixtures::copyExample(self::$root);
        RecordedEvents::reset();
    }

    protected function tearDown(): void
    {
        self::$safeMode = false;
        $schema = new Schema(static::$db);
        foreach (self::TABLES as $table) {
            $schema->dropIfExists($table);
        }
        // Only extensions' migrations have a ":" in their names.
        static::$db->execute('DELETE FROM migrations WHERE name LIKE ?', ['%:%']);
        static::$db->execute('DELETE FROM extensions');
        foreach (glob(self::$root . '/*', GLOB_ONLYDIR) ?: [] as $vendor) {
            ExtensionFixtures::remove($vendor);
        }
        parent::tearDown();
    }

    public function testAdministratorsInstallExtensionsInTheControlPanel(): void
    {
        $admin = $this->adminClient();
        $admin->get('/admin/extensions')->assertOk()
            ->assertSee('Welcome wall')->assertSee(self::WALL)->assertSee('Not installed')
            ->assertSee('action="/admin/extensions/example/welcome-wall/install"');
        $this->client->get('/')->assertOk()->assertDontSee('welcome-wall/css/wall.css');

        $installed = $admin->follow($admin->post('/admin/extensions/example/welcome-wall/install')->assertRedirect('/admin/extensions'));

        $installed->assertOk()->assertSee('Welcome wall is installed and turned on.')->assertSee('action="/admin/extensions/example/welcome-wall/disable"');
        $record = $this->row('SELECT version, is_enabled FROM extensions WHERE id = ?', [self::WALL]) ?? [];
        self::assertSame(['1.0.0', true], [$record['version'] ?? null, (bool) ($record['is_enabled'] ?? false)]);
        self::assertTrue(new Schema(static::$db)->hasTable('example_welcome_wall'));
        self::assertSame([self::WALL . ':2026_12_14_000100_create_wall'], $this->extensionMigrations());
        $log = $this->row("SELECT action, target_type, details FROM admin_log WHERE action LIKE 'extension%' ORDER BY id DESC") ?? [];
        self::assertSame(['extension_install', 'extension'], [$log['action'] ?? null, $log['target_type'] ?? null]);
        self::assertSame(['id' => self::WALL, 'version' => '1.0.0'], json_decode((string) $log['details'], true));
        $admin->get('/admin')->assertOk()->assertSee(self::WALL);

        // Its stylesheet is in every page's head, with the file's fingerprint.
        $home = $this->client->get('/')->assertOk();
        self::assertMatchesRegularExpression('~<link rel="stylesheet" href="/extensions/example/welcome-wall/css/wall\.css\?v=[0-9a-f]{12}">~', $home->body());
        // Its box on the start page shows only once someone is on the wall.
        $home->assertDontSee('href="/welcome"');
        $this->client->get('/welcome')->assertOk()->assertSee('<h1>Welcome wall</h1>')->assertSee('Nobody has joined lately.');
    }

    public function testNewMembersAreWelcomed(): void
    {
        $this->clock->advance(Duration::fromHours(15 * 24));
        $this->install();
        $wally = $this->newClient();
        $form = $wally->get('/register')->assertOk();
        $this->clock->advance(Duration::fromSeconds(10));
        $wally->post('/register', [
            ...$this->registrationFields($form),
            'username' => 'Wally',
            'email' => 'wally@example.test',
            'password' => 'A-good-passphrase-7',
            'password_confirmation' => 'A-good-passphrase-7',
            'website' => '',
        ])->assertRedirect('/');

        // The extension heard that Wally joined, and put them on its wall.
        $id = (int) $this->scalar("SELECT id FROM users WHERE username = 'Wally'");
        self::assertSame([$id], array_map(intval(...), static::$db->column('SELECT user_id FROM example_welcome_wall')));
        $this->newClient()->get('/')->assertOk()->assertSee('href="/welcome"')->assertSee('New members')->assertSee('Wally');
        $this->newClient()->get('/welcome')->assertOk()->assertSee('Wally')->assertDontSee('Nobody has joined lately.');
        $this->newClient()->get('/welcome', ['Accept-Language' => 'de'])->assertOk()->assertSee('<h1>Willkommenswand</h1>');

        // Wally's posts carry a badge for two weeks; the administrator joined long before.
        $thread = $this->startThread($wally, 'Hello from Wally', 'My first post here');
        $this->reply($this->adminClient(), $thread, 'Welcome, Wally!');
        $page = $this->client->follow($this->client->get('/threads/' . $thread))->assertOk();
        self::assertSame(1, substr_count($page->body(), 'class="welcome-badge"'));
        $page->assertSee('New member');

        $this->clock->advance(Duration::fromHours(15 * 24));
        $this->client->follow($this->client->get('/threads/' . $thread))->assertOk()->assertSee('Welcome, Wally!')->assertDontSee('class="welcome-badge"');
    }

    public function testExtensionFilesAreServedSafely(): void
    {
        $this->install();
        $directory = self::$root . '/' . self::WALL;
        ExtensionFixtures::put($directory . '/public/img/mark.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        ExtensionFixtures::put($directory . '/public/secret.php', '<?php echo "code";');
        ExtensionFixtures::put($directory . '/public/.hidden.css', 'body { color: red }');
        ExtensionFixtures::put(self::$root . '/example/outside.css', 'body { color: red }');
        symlink(self::$root . '/example/outside.css', $directory . '/public/linked.css');

        $css = $this->client->get('/extensions/example/welcome-wall/css/wall.css')->assertOk();
        self::assertSame((string) file_get_contents($directory . '/public/css/wall.css'), $css->body());
        self::assertSame(['text/css; charset=utf-8', 'nosniff', 'public, max-age=300'], [$css->header('Content-Type'), $css->header('X-Content-Type-Options'), $css->header('Cache-Control')]);
        $etag = (string) $css->header('ETag');
        $fingerprinted = $this->client->get('/extensions/example/welcome-wall/css/wall.css?v=' . trim($etag, '"'))->assertOk();
        self::assertSame('public, max-age=31536000, immutable', $fingerprinted->header('Cache-Control'));
        $this->client->get('/extensions/example/welcome-wall/css/wall.css', ['If-None-Match' => $etag])->assertStatus(304);

        // An SVG opened on its own runs no scripts.
        $svg = $this->client->get('/extensions/example/welcome-wall/img/mark.svg')->assertOk();
        self::assertSame('image/svg+xml', $svg->header('Content-Type'));
        self::assertStringContainsString('sandbox', (string) $svg->header('Content-Security-Policy'));

        foreach (['secret.php', '.hidden.css', 'linked.css', 'css/missing.css', 'css', '../extension.json', 'css/../../extension.json', 'css/%2e%2e/%2e%2e/extension.json'] as $path) {
            self::assertSame(404, $this->client->get('/extensions/example/welcome-wall/' . $path)->status(), $path);
        }
        $this->client->get('/extensions/example/unknown/css/wall.css')->assertStatus(404);
        $this->client->get('/extensions/Example/welcome-wall/css/wall.css')->assertStatus(404);

        // Only extensions that run have their files served.
        $this->manager()->disable(self::WALL);
        $this->client->get('/extensions/example/welcome-wall/css/wall.css')->assertStatus(404);
    }

    public function testTurningOffKeepsTheDataAndUninstallingRemovesIt(): void
    {
        $this->install();
        static::$db->insert('example_welcome_wall', ['user_id' => 1, 'joined_at' => $this->clock->timestamp()]);
        $admin = $this->adminClient();

        $admin->follow($admin->post('/admin/extensions/example/welcome-wall/disable'))->assertOk()
            ->assertSee('Welcome wall is turned off.')->assertSee('action="/admin/extensions/example/welcome-wall/enable"');
        $this->client->get('/')->assertOk()->assertDontSee('wall.css')->assertDontSee('href="/welcome"');
        $this->client->get('/welcome')->assertStatus(404);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM example_welcome_wall'));

        $admin->follow($admin->post('/admin/extensions/example/welcome-wall/enable'))->assertSee('Welcome wall is turned on.');
        $this->client->get('/')->assertOk()->assertSee('href="/welcome"');

        $admin->follow($admin->post('/admin/extensions/example/welcome-wall/uninstall'))->assertOk()
            ->assertSee('Welcome wall is uninstalled.')->assertSee('action="/admin/extensions/example/welcome-wall/install"');
        self::assertFalse(new Schema(static::$db)->hasTable('example_welcome_wall'));
        self::assertSame([], $this->extensionMigrations());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM extensions'));
        self::assertSame(['extension_uninstall', 'extension_enable', 'extension_disable'], array_map(strval(...), static::$db->column("SELECT action FROM admin_log WHERE action LIKE 'extension%' ORDER BY id DESC LIMIT 3")));

        $admin->follow($admin->post('/admin/extensions/example/welcome-wall/disable'))->assertSee('It is not installed.');
        $admin->post('/admin/extensions/example/welcome-wall/explode')->assertStatus(404);
        $admin->post('/admin/extensions/Example/welcome-wall/install')->assertStatus(404);
        $admin->post('/admin/extensions/example/welcome-wall/install', withToken: false)->assertStatus(419);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM extensions'));
    }

    public function testOnlyFullAdministratorsManageExtensions(): void
    {
        $helper = $this->createMember('Settings helper', 'Member-pass-15-x');
        $group = static::$db->insert('user_groups', ['title' => 'Settings helpers', 'user_title' => '', 'style' => '', 'display_priority' => 0, 'is_system' => false, 'is_staff' => true, 'created_at' => $this->clock->timestamp()]);
        $permissions = $this->app()->container->get(PermissionService::class);
        $permissions->saveEntries($group, 0, ['admin.access' => PermissionValue::Allow, 'admin.settings' => PermissionValue::Allow]);
        $this->app()->container->get(UserRepository::class)->setGroups($helper->id, SystemGroup::Registered->value, [$group]);
        $permissions->rebuildAll();
        $client = $this->newClient();
        $client->login('Settings helper', 'Member-pass-15-x')->assertRedirect('/');

        $client->get('/admin/extensions')->assertStatus(403)->assertSee('Only members of the Administrators group can manage extensions');
        $client->post('/admin/extensions/example/welcome-wall/install')->assertStatus(403);
        $client->get('/admin')->assertOk()->assertDontSee('href="/admin/extensions"');
        $this->memberClient('Extensa')->get('/admin/extensions')->assertStatus(403);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM extensions'));
        $this->adminClient()->get('/admin')->assertOk()->assertSee('href="/admin/extensions"');
    }

    public function testTheCommandLineManagesThemToo(): void
    {
        [$code, $printed] = $this->command(['list']);
        self::assertSame(0, $code, $printed);
        self::assertMatchesRegularExpression('~example/welcome-wall\s+│?\s*1\.0\.0\s+│?\s*available~u', $printed);

        [$code, $printed] = $this->command(['install', self::WALL]);
        self::assertSame([0, true], [$code, str_contains($printed, 'example/welcome-wall is installed and turned on.')], $printed);
        [$code, $printed] = $this->command(['install', self::WALL]);
        self::assertSame([1, true], [$code, str_contains($printed, 'It is already installed.')], $printed);
        [, $printed] = $this->command(['list']);
        self::assertMatchesRegularExpression('~example/welcome-wall\s+│?\s*1\.0\.0\s+│?\s*enabled~u', $printed);

        // Uninstalling deletes data, so it asks first; without an answer, nothing happens.
        [$code, $printed] = $this->command(['uninstall', self::WALL]);
        self::assertSame([1, true], [$code, str_contains($printed, 'Nothing was changed.')], $printed);
        self::assertTrue(new Schema(static::$db)->hasTable('example_welcome_wall'));

        // Extensions add commands of their own, but cannot take the board's names.
        static::$db->insert('example_welcome_wall', ['user_id' => 1, 'joined_at' => $this->clock->timestamp()]);
        [$code, $printed] = $this->console(['inferno', 'welcome-wall']);
        self::assertSame([0, true, true], [$code, str_contains($printed, 'Welcome wall: 1 member(s)'), str_contains($printed, 'Admin')], $printed);
        [, $printed] = $this->console(['inferno', 'list']);
        self::assertStringContainsString('Show who is on the welcome wall', $printed);

        [$code, $printed] = $this->command(['uninstall', self::WALL, '--yes']);
        self::assertSame([0, true], [$code, str_contains($printed, 'example/welcome-wall is uninstalled.')], $printed);
        self::assertFalse(new Schema(static::$db)->hasTable('example_welcome_wall'));
        [$code, $printed] = $this->console(['inferno', 'welcome-wall']);
        self::assertSame([1, true], [$code, str_contains($printed, 'Unknown command "welcome-wall"')], $printed);

        [$code, $printed] = $this->command(['install', '../etc']);
        self::assertSame([1, true], [$code, str_contains($printed, 'Usage: bin/inferno extension')], $printed);
    }

    public function testUpdatesRunBeforeTheNewVersionDoes(): void
    {
        $this->install();
        $directory = self::$root . '/' . self::WALL;
        $this->setVersion('1.1.0');
        ExtensionFixtures::put($directory . '/migrations/2026_12_20_000100_create_notes.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Inferno\Database\Migration;
            use Inferno\Database\Schema\Blueprint;
            use Inferno\Database\Schema\Schema;

            return new class extends Migration {
                public function up(Schema $schema): void
                {
                    $schema->create('example_welcome_wall_notes', static function (Blueprint $t): void {
                        $t->id();
                        $t->string('note', 100);
                    });
                }

                public function down(Schema $schema): void
                {
                    $schema->dropIfExists('example_welcome_wall_notes');
                }
            };
            PHP);

        // New files with their update not run yet: the extension waits, and says why.
        $this->client->get('/')->assertOk()->assertDontSee('wall.css');
        $this->client->get('/welcome')->assertStatus(404);
        $admin = $this->adminClient();
        $admin->get('/admin/extensions')->assertOk()->assertSee('Update ready')
            ->assertSee('Its files are version 1.1.0; version 1.0.0 is installed.')
            ->assertSee('action="/admin/extensions/example/welcome-wall/update"');
        self::assertSame([self::WALL], array_map(static fn ($s): string => $s->id, $this->manager()->pendingUpdates()));

        $admin->follow($admin->post('/admin/extensions/example/welcome-wall/update'))->assertOk()->assertSee('Welcome wall is updated to version 1.1.0.');
        self::assertSame('1.1.0', $this->scalar('SELECT version FROM extensions WHERE id = ?', [self::WALL]));
        self::assertTrue(new Schema(static::$db)->hasTable('example_welcome_wall_notes'));
        self::assertSame([self::WALL . ':2026_12_14_000100_create_wall', self::WALL . ':2026_12_20_000100_create_notes'], $this->extensionMigrations());
        $this->client->get('/welcome')->assertOk();
        self::assertMatchesRegularExpression('~welcome-wall/css/wall\.css\?v=~', $this->client->get('/')->body());
        $this->assertRefused(fn () => $this->manager()->update(self::WALL), 'no_update');

        // Older files than what ran are not taken for an update.
        $this->setVersion('1.0.5');
        $admin->get('/admin/extensions')->assertOk()->assertSee('Its files are version 1.0.5, older than the installed version 1.1.0.');
        $admin->follow($admin->post('/admin/extensions/example/welcome-wall/update'))->assertSee('Its files are version 1.0.5, older than the installed version 1.1.0.');
        $this->client->get('/welcome')->assertStatus(404);

        // Uninstalling undoes every migration, the newest first.
        $this->setVersion('1.1.0');
        $this->manager()->uninstall(self::WALL);
        self::assertFalse(new Schema(static::$db)->hasTable('example_welcome_wall_notes'));
        self::assertFalse(new Schema(static::$db)->hasTable('example_welcome_wall'));
        self::assertSame([], $this->extensionMigrations());
    }

    public function testAnExtensionThatFailsToStartIsLeftOut(): void
    {
        ExtensionFixtures::write(self::$root, 'test/broken', [
            'name' => 'Broken at start',
            'version' => '1.0.0',
            'namespace' => 'Test\\BrokenStart\\',
            'class' => 'Test\\BrokenStart\\BrokenStart',
        ], ['src/BrokenStart.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Test\BrokenStart;

            use Inferno\Extension\Extension;
            use Inferno\Extension\ExtensionContext;

            final class BrokenStart extends Extension
            {
                public function boot(ExtensionContext $context): void
                {
                    $context->hook('forum.index.top', static fn (): string => 'HALF-REGISTERED');
                    throw new \RuntimeException('Boom while starting');
                }
            }
            PHP]);
        $this->install('test/broken');
        $this->install();

        // The board and the other extension work; nothing of the broken one is left half registered.
        $this->client->get('/')->assertOk()->assertDontSee('HALF-REGISTERED')->assertSee('welcome-wall/css/wall.css');
        $this->adminClient()->get('/admin/extensions')->assertOk()->assertSee('It could not start: Boom while starting');
        self::assertStringContainsString('The extension test/broken failed to start: Boom while starting', $this->logged());
    }

    public function testExtensionsThatNeedOthersRunOnlyWithThem(): void
    {
        ExtensionFixtures::write(self::$root, 'test/needs-wall', ['name' => 'Needs the wall', 'version' => '1.0.0', 'requires' => [self::WALL => '^1.0']]);
        ExtensionFixtures::write(self::$root, 'test/needs-new-wall', ['name' => 'Needs a newer wall', 'version' => '1.0.0', 'requires' => [self::WALL => '^2.0']]);
        self::assertSame(ExtensionState::Incompatible, $this->manager()->status('test/needs-wall')->state);
        $this->assertRefused(fn () => $this->manager()->install('test/needs-wall'), 'needs_extension');

        $this->install();
        $this->install('test/needs-wall');
        $this->assertRefused(fn () => $this->manager()->install('test/needs-new-wall'), 'needs_extension');
        $this->adminClient()->get('/admin/extensions')->assertOk()->assertSee('It needs the extension example/welcome-wall (^2.0), installed and turned on.');

        // The wall cannot go while another extension needs it.
        $this->assertRefused(fn () => $this->manager()->disable(self::WALL), 'needed_by_enabled');
        $this->manager()->disable('test/needs-wall');
        $this->manager()->disable(self::WALL);
        $this->assertRefused(fn () => $this->manager()->enable('test/needs-wall'), 'needs_extension');
        $this->assertRefused(fn () => $this->manager()->uninstall(self::WALL), 'needed_by_installed');

        // Turned off behind the board's back, the wall takes the extension that needs it along.
        $this->manager()->enable(self::WALL);
        $this->manager()->enable('test/needs-wall');
        $this->app()->container->get(ExtensionStore::class)->setEnabled(self::WALL, false);
        $registry = $this->app()->container->get(ExtensionRegistry::class);
        self::assertSame([], $registry->loaded());
        self::assertSame('needs_extension', ($registry->problems()['test/needs-wall'] ?? null)?->key);

        $this->manager()->uninstall('test/needs-wall');
        $this->manager()->uninstall(self::WALL);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM extensions'));
    }

    public function testPagesMustNotClashWithTheBoardsOrAnotherExtensions(): void
    {
        ExtensionFixtures::write(self::$root, 'test/home', ['name' => 'Takes the start page', 'version' => '1.0.0', 'namespace' => 'Test\\TakeHome\\'], [
            'src/Controller/HomeController.php' => $this->controllerSource('Test\\TakeHome', "#[Get('/', name: 'take-home')]", 'TAKEN'),
        ]);
        $this->assertRefused(fn () => $this->manager()->install('test/home'), 'routes', 'Duplicate route GET /.');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM extensions'));
        self::assertSame([], $this->extensionMigrations());

        $this->install();
        ExtensionFixtures::write(self::$root, 'test/second-wall', ['name' => 'Second wall', 'version' => '1.0.0', 'namespace' => 'Test\\SecondWall\\'], [
            'src/Controller/WallController.php' => $this->controllerSource('Test\\SecondWall', "#[Get('/welcome', name: 'second-wall')]", 'SECOND WALL'),
        ]);
        $this->assertRefused(fn () => $this->manager()->install('test/second-wall'), 'routes', 'Duplicate route GET /welcome.');

        // With the wall off, it fits, and then the wall does not.
        $this->manager()->disable(self::WALL);
        $this->manager()->install('test/second-wall');
        $this->client->get('/welcome')->assertOk()->assertSee('SECOND WALL');
        $this->assertRefused(fn () => $this->manager()->enable(self::WALL), 'routes', 'Duplicate route GET /welcome.');

        // Turned on behind the board's back, the first in order keeps the address; the other's pages are left out, and the panel says so.
        $this->app()->container->get(ExtensionStore::class)->setEnabled(self::WALL, true);
        $this->client->get('/welcome')->assertOk()->assertSee('<h1>Welcome wall</h1>')->assertDontSee('SECOND WALL');
        $this->adminClient()->get('/admin/extensions')->assertOk()->assertSee('Its pages could not be added: Duplicate route GET /welcome.');
    }

    public function testListenersCanRefuseOrHoldBackPosts(): void
    {
        $this->writeGuard();
        $this->install('test/guard');
        $mira = $this->memberClient('Guarded Mira');

        $refused = $mira->postJson('/forums/' . self::GENERAL . '/post-thread', ['title' => 'Not allowed', 'message' => 'This is forbidden'])->assertStatus(422);
        self::assertStringContainsString('Guard says no.', $refused->body());
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM threads WHERE title = 'Not allowed'"));

        $thread = $this->startThread($mira, 'Allowed thread', 'A fine first post');
        $submitted = RecordedEvents::$events[1] ?? null;
        self::assertInstanceOf(PostSubmitting::class, $submitted);
        self::assertSame(['Allowed thread', 'A fine first post', null, self::GENERAL], [$submitted->title, $submitted->message, $submitted->thread, $submitted->node->id]);
        self::assertSame([PostSubmitting::class, PostSubmitting::class, ThreadCreated::class], RecordedEvents::classes());

        // Held back until a moderator approves it, unless a moderator posts it.
        $held = $this->reply($mira, $thread, 'Please hold me for a moment');
        self::assertSame('moderated', $this->scalar('SELECT state FROM posts WHERE id = ?', [$held]));
        // The queue tells moderators what the extension said; the member's page does not.
        $this->adminClient()->get('/mod/approvals')->assertOk()->assertSee('Please hold me for a moment')->assertSee('Guard wants a second look.');
        $mira->follow($mira->get("/posts/{$held}"))->assertOk()->assertSee('Please hold me for a moment')->assertDontSee('Guard wants a second look.');
        $own = $this->reply($this->adminClient(), $thread, 'Moderators may: hold me');
        self::assertSame('visible', $this->scalar('SELECT state FROM posts WHERE id = ?', [$own]));
        $created = array_values(array_filter(RecordedEvents::$events, static fn (object $e): bool => $e instanceof PostCreated));
        self::assertSame([$held, $own], array_map(static fn (PostCreated $e): int => $e->post->id, $created));
        self::assertSame([false, true], array_map(static fn (PostCreated $e): bool => $e->isVisible(), $created));

        // An edit can be refused, but not held back.
        $first = (int) $this->thread($thread)['first_post_id'];
        $mira->postJson("/posts/{$first}/edit", ['message' => 'Now forbidden'])->assertStatus(422);
        self::assertSame('A fine first post', $this->scalar('SELECT message FROM posts WHERE id = ?', [$first]));
        $this->pass();
        $mira->postJson("/posts/{$first}/edit", ['message' => 'Edited, hold me'])->assertOk();
        self::assertSame(['Edited, hold me', 'visible'], array_values($this->row('SELECT message, state FROM posts WHERE id = ?', [$first]) ?? []));
        $edited = array_values(array_filter(RecordedEvents::$events, static fn (object $e): bool => $e instanceof PostEdited));
        self::assertCount(1, $edited);
        self::assertSame(['A fine first post', 'Edited, hold me'], [$edited[0]->previousMessage, $edited[0]->post->message]);
    }

    public function testCronRunsExtensionsTasksEachOnItsOwn(): void
    {
        $this->install();
        ExtensionFixtures::write(self::$root, 'test/cron', [
            'name' => 'Failing task',
            'version' => '1.0.0',
            'namespace' => 'Test\\FailingTask\\',
            'class' => 'Test\\FailingTask\\FailingTask',
        ], ['src/FailingTask.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Test\FailingTask;

            use Inferno\Extension\Extension;
            use Inferno\Extension\ExtensionContext;

            final class FailingTask extends Extension
            {
                public function boot(ExtensionContext $context): void
                {
                    // Named first, so it runs before the wall's task.
                    $context->cron('A task that fails', static fn (): int => throw new \RuntimeException('Task broke'));
                }
            }
            PHP]);
        $this->install('test/cron');
        $now = $this->clock->timestamp();
        static::$db->insertMany('example_welcome_wall', [
            ['user_id' => 1, 'joined_at' => $now - 100 * 86400],
            ['user_id' => 1, 'joined_at' => $now - 10 * 86400],
        ]);

        [$code, $printed] = $this->command([], CronCommand::class);

        self::assertSame(1, $code, $printed);
        self::assertMatchesRegularExpression('~Old welcome wall entries \(example/welcome-wall\)\s+1~', $printed);
        self::assertStringContainsString('A task that fails (test/cron): Task broke', $printed);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM example_welcome_wall'));
        self::assertStringContainsString('The cron task "A task that fails" of test/cron failed: Task broke', $this->logged());
    }

    public function testSafeModeStopsEveryExtension(): void
    {
        $this->writeGuard();
        $this->install();
        $this->install('test/guard');
        self::$safeMode = true;

        $this->client->get('/')->assertOk()->assertDontSee('wall.css');
        $this->client->get('/welcome')->assertStatus(404);
        // Posts pass the guard: none of its listeners run.
        $this->startThread($this->memberClient('Safe Sam'), 'Safe mode', 'Nothing here is forbidden in safe mode');
        self::assertSame([], RecordedEvents::$events);

        // They can still be managed, to turn off the one that broke the board.
        $admin = $this->adminClient();
        $admin->get('/admin/extensions')->assertOk()->assertSee('Safe mode is on: no extension runs.');
        $admin->follow($admin->post('/admin/extensions/test/guard/disable'))->assertSee('Guard is turned off.');
        [, $printed] = $this->command(['list']);
        self::assertStringContainsString('Safe mode is on (extensions.safe_mode): no extension runs.', $printed);
    }

    private function manager(): ExtensionManager
    {
        return $this->app()->container->get(ExtensionManager::class);
    }

    private function install(string $id = self::WALL): void
    {
        $this->manager()->install($id);
    }

    /**
     * @return list<string>
     */
    private function extensionMigrations(): array
    {
        return array_map(strval(...), static::$db->column('SELECT name FROM migrations WHERE name LIKE ? ORDER BY name', ['%:%']));
    }

    private function setVersion(string $version): void
    {
        $file = self::$root . '/' . self::WALL . '/extension.json';
        $manifest = json_decode((string) file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $manifest['version'] = $version;
        file_put_contents($file, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @param Closure(): mixed $action
     */
    private function assertRefused(Closure $action, string $problem, ?string $error = null): void
    {
        try {
            $action();
            self::fail("It was not refused ({$problem}).");
        } catch (ExtensionException $e) {
            self::assertSame($problem, $e->problem->key);
            if ($error !== null) {
                self::assertSame($error, $e->problem->arguments['error'] ?? null);
            }
        }
    }

    /**
     * Runs a command as `bin/inferno` would, after the extensions started.
     *
     * @param list<string> $arguments
     * @param class-string<\Inferno\Console\Command> $class
     * @return array{0: int, 1: string} exit code, output
     */
    private function command(array $arguments, string $class = ExtensionCommand::class): array
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $app = $this->app();
        $app->bootExtensions();
        $code = $app->container->get($class)->run(new Input($arguments, false), new Output($stream));
        rewind($stream);
        return [$code, (string) stream_get_contents($stream)];
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string} exit code, output
     */
    private function console(array $argv): array
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $code = new ConsoleApplication($this->app())->run($argv, new Output($stream));
        rewind($stream);
        return [$code, (string) stream_get_contents($stream)];
    }

    /** What the board logged today (tests log to a directory of their own). */
    private function logged(): string
    {
        return implode("\n", array_map(
            static fn (string $line): string => (string) (json_decode($line, true)['message'] ?? ''),
            file(sys_get_temp_dir() . '/inferno-test-logs/inferno-' . gmdate('Y-m-d') . '.log', FILE_IGNORE_NEW_LINES) ?: [],
        ));
    }

    /**
     * An extension that refuses posts saying "forbidden", holds back those
     * saying "hold me", and notes every event about posts it hears.
     */
    private function writeGuard(): void
    {
        ExtensionFixtures::write(self::$root, 'test/guard', [
            'name' => 'Guard',
            'version' => '1.0.0',
            'namespace' => 'Test\\Guard\\',
            'class' => 'Test\\Guard\\Guard',
        ], ['src/Guard.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Test\Guard;

            use Inferno\Event\PostCreated;
            use Inferno\Event\PostEdited;
            use Inferno\Event\PostSubmitting;
            use Inferno\Event\ThreadCreated;
            use Inferno\Extension\Extension;
            use Inferno\Extension\ExtensionContext;
            use Inferno\Tests\Support\RecordedEvents;

            final class Guard extends Extension
            {
                public function boot(ExtensionContext $context): void
                {
                    $context->listen(PostSubmitting::class, static function (PostSubmitting $post): void {
                        RecordedEvents::record($post);
                        if (str_contains($post->message, 'forbidden')) {
                            $post->reject('Guard says no.');
                        }
                        if (str_contains($post->message, 'hold me')) {
                            $post->holdForApproval('Guard wants a second look.');
                        }
                    });
                    foreach ([ThreadCreated::class, PostCreated::class, PostEdited::class] as $event) {
                        $context->listen($event, RecordedEvents::record(...));
                    }
                }
            }
            PHP]);
    }

    private function controllerSource(string $namespace, string $attribute, string $text): string
    {
        $class = str_contains($attribute, "'/'") ? 'HomeController' : 'WallController';
        return <<<PHP
            <?php

            declare(strict_types=1);

            namespace {$namespace}\\Controller;

            use Inferno\\Http\\Controller;
            use Inferno\\Http\\Response;
            use Inferno\\Routing\\Attribute\\Get;

            final class {$class} extends Controller
            {
                {$attribute}
                public function show(): Response
                {
                    return new Response('{$text}');
                }
            }
            PHP;
    }
}
