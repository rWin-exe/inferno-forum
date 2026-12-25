<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Cache\ArrayCache;
use Inferno\Cache\Cache;
use Inferno\Database\Connection;
use Inferno\Discovery\IndexNowTransport;
use Inferno\Install\Installer;
use Inferno\Kernel\Application;
use Inferno\Kernel\Clock;
use Inferno\Kernel\FrozenClock;
use Inferno\Link\PageFetcher;
use Inferno\Mail\ArrayTransport;
use Inferno\Mail\Transport;
use Inferno\Push\PushTransport;
use Inferno\Support\Logger;
use Inferno\Tests\Support\BoardDirectory;
use Inferno\Tests\Support\RecordingPushTransport;
use Inferno\Tests\Support\RecordingImageFetcher;
use Inferno\Tests\Support\RecordingIndexNowTransport;
use Inferno\Tests\Support\RecordingOembedLookup;
use Inferno\Tests\Support\RecordingPageFetcher;
use Inferno\Tests\Support\RecordingWebhookTransport;
use Inferno\Tests\Support\TestDatabase;
use Inferno\Webhook\HostResolver;
use Inferno\Webhook\WebhookTransport;
use Inferno\Media\ImageFetcher;
use Inferno\Media\OembedLookup;
use Inferno\Tests\Support\TestClient;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\User\UserService;
use PHPUnit\Framework\TestCase;

/**
 * Boots the real application against a real database. The engine is chosen
 * with INFERNO_TEST_DB (sqlite | pgsql | mysql). The schema is installed once
 * per test class; every test runs inside a transaction that is rolled back.
 */
abstract class IntegrationTestCase extends TestCase
{
    public const string ADMIN_PASSWORD = 'Correct-horse-battery-9';
    protected const string KEY = 'K7gNU3sdo+OL0wNhqoVWhr3g6s1xYv72ol/pe/Unols=';

    protected static Connection $db;
    /** Wrap each test in a rolled-back transaction (disable to test commit-time behaviour). */
    protected static bool $transactional = true;
    protected FrozenClock $clock;
    protected ArrayCache $cache;
    protected ArrayTransport $mail;
    protected RecordingPushTransport $push;
    protected RecordingWebhookTransport $webhooks;
    protected RecordingImageFetcher $images;
    protected RecordingIndexNowTransport $indexNow;
    protected RecordingOembedLookup $oembed;
    protected RecordingPageFetcher $pages;
    protected TestClient $client;

    public static function setUpBeforeClass(): void
    {
        static::$db = TestDatabase::connect();
        TestDatabase::dropAllTables(static::$db);
        $app = self::application(static::$db, new FrozenClock(1_800_000_000), new ArrayCache(), new ArrayTransport(), new RecordingPushTransport(), new RecordingWebhookTransport());
        $app->container->get(Installer::class)->install('Test Board', 'Admin', 'admin@example.test', self::ADMIN_PASSWORD);
    }

    public static function tearDownAfterClass(): void
    {
        self::removeImageCache();
    }

    protected function setUp(): void
    {
        if (static::$transactional) {
            static::$db->begin();
        }
        $this->clock = new FrozenClock(1_800_000_000);
        $this->cache = new ArrayCache($this->clock);
        $this->mail = new ArrayTransport();
        $this->push = new RecordingPushTransport();
        $this->webhooks = new RecordingWebhookTransport();
        $this->images = new RecordingImageFetcher();
        $this->indexNow = new RecordingIndexNowTransport();
        $this->oembed = new RecordingOembedLookup();
        $this->pages = new RecordingPageFetcher();
        $this->client = $this->newClient();
    }

    protected function tearDown(): void
    {
        if (static::$transactional) {
            static::$db->rollBack();
        }
        // Every client has a board of its own, which only PHP's garbage collector frees. Left to itself
        // it waits for a number of objects, not for the memory that their texts and routes take.
        if (memory_get_usage() > 256 * 1024 ** 2) {
            unset($this->client);
            gc_collect_cycles();
        }
    }

    /**
     * After the clock moved past the confirmation window (15 minutes): the
     * member confirms again with their password, as on the confirmation page.
     */
    protected function confirmAgain(TestClient $client, string $password = self::ADMIN_PASSWORD): void
    {
        $client->post('/confirm', ['password' => $password])->assertRedirect();
    }

    protected function newClient(): TestClient
    {
        return new TestClient(fn (): Application => $this->app());
    }

    protected function app(): Application
    {
        return $this->prepare(self::application(static::$db, $this->clock, $this->cache, $this->mail, $this->push, $this->webhooks, $this->images, $this->indexNow, $this->oembed, $this->pages));
    }

    /** The application on another database, as a board that moved there runs (with this test's clock, mail and so on). */
    protected function appOn(Connection $db): Application
    {
        return $this->prepare(self::application($db, $this->clock, new ArrayCache(), $this->mail, $this->push, $this->webhooks));
    }

    /** Lets a test class adjust every application it boots, for example to swap in a service. */
    protected function prepare(Application $app): Application
    {
        return $app;
    }

    /** Puts a member into further groups, as the board does it: with the rights that go with them. */
    protected function joinGroups(int $userId, int ...$groups): void
    {
        $users = $this->app()->container->get(UserRepository::class);
        $users->setGroups($userId, (int) $this->scalar('SELECT primary_group_id FROM users WHERE id = ?', [$userId]), [...$users->secondaryGroupIds($userId), ...array_values($groups)]);
    }

    /**
     * An established member: active, with an address they confirmed (pass
     * $confirmed: false for one who never opened a confirmation link).
     */
    protected function createMember(string $name, string $password = 'Member-password-1', int $group = 2, bool $confirmed = true): User
    {
        $user = $this->app()->container->get(UserService::class)->create($name, strtolower(preg_replace('/\W/', '', $name)) . '@example.test', $password, $group);
        if (!$confirmed) {
            return $user;
        }
        static::$db->update('users', ['email_confirmed_at' => $user->createdAt], ['id' => $user->id]);
        return $this->user($user->id);
    }

    protected function user(int $id): User
    {
        return $this->app()->container->get(UserRepository::class)->find($id) ?? throw new \LogicException("No user {$id}");
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function row(string $sql, array $params = []): ?array
    {
        $row = static::$db->first($sql, $params);
        return $row === null ? null : array_map(self::asAtTheTop(...), $row);
    }

    protected function scalar(string $sql, array $params = []): mixed
    {
        return self::asAtTheTop(static::$db->scalar($sql, $params));
    }

    /** What the board stored, with the addresses it has at the top of a website (see BoardDirectory). */
    private static function asAtTheTop(mixed $value): mixed
    {
        return is_string($value) ? BoardDirectory::strip($value) : $value;
    }

    /**
     * The hidden fields of a registration form, with its proof of work solved
     * the way a browser solves it.
     *
     * @return array<string, string>
     */
    protected function registrationFields(\Inferno\Tests\Support\TestResponse $page): array
    {
        preg_match('/name="_form" value="([^"]+)"/', $page->body(), $form);
        preg_match('/name="pow_challenge" value="([^"]+)"/', $page->body(), $challenge);
        $challenge = html_entity_decode($challenge[1] ?? '');
        return [
            '_form' => $form[1] ?? '',
            'pow_challenge' => $challenge,
            'pow' => $challenge !== '' ? \Inferno\Security\RegistrationCheck::solve($challenge) : '',
        ];
    }

    /**
     * Configuration a test class needs besides the defaults below, for every
     * application it boots (also the one that installs the board).
     *
     * @return array<string, mixed>
     */
    protected static function config(): array
    {
        return [];
    }

    /**
     * @return list<array{string, string}> table and column, for every column in the database
     */
    protected function databaseColumns(): array
    {
        $db = static::$db;
        if ($db->driver() === 'sqlite') {
            $columns = [];
            foreach ($db->column("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'") as $table) {
                foreach ($db->select('PRAGMA table_info("' . $table . '")') as $column) {
                    $columns[] = [(string) $table, (string) $column['name']];
                }
            }
            return $columns;
        }
        $sql = $db->driver() === 'pgsql'
            ? 'SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = current_schema()'
            : 'SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()';
        return array_map(static fn (array $r): array => [(string) $r['t'], (string) $r['c']], $db->select($sql));
    }

    /** Empties the image proxy's cache of this test process. */
    protected static function removeImageCache(): void
    {
        $directory = self::imageCacheDirectory();
        // Only ever this test's own directory under the system's temporary directory.
        if (!str_starts_with($directory, sys_get_temp_dir() . '/inferno-test-image-proxy-') || !is_dir($directory)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }

    /** Where the image proxy keeps images in tests (one directory per test process). */
    protected static function imageCacheDirectory(): string
    {
        return sys_get_temp_dir() . '/inferno-test-image-proxy-' . getmypid();
    }

    private static function application(Connection $db, Clock $clock, ArrayCache $cache, ArrayTransport $mail, RecordingPushTransport $push, RecordingWebhookTransport $webhooks, ?RecordingImageFetcher $images = null, ?RecordingIndexNowTransport $indexNow = null, ?RecordingOembedLookup $oembed = null, ?RecordingPageFetcher $pages = null): Application
    {
        $app = new Application(dirname(__DIR__, 2), array_replace_recursive([
            'app' => ['env' => 'testing', 'key' => self::KEY, 'url' => BoardDirectory::url(), 'tasks_by_visits' => false],
            'images' => ['proxy_path' => self::imageCacheDirectory()],
            // Never a bucket a development board's config/local.php names.
            'storage' => ['driver' => 'local'],
            // Cheap hashing keeps the suite fast; production uses the configured cost.
            'security' => ['password' => ['memory_cost' => 8192, 'time_cost' => 1, 'threads' => 1]],
        ], static::config()));
        $app->container->instance(Connection::class, $db);
        $app->container->instance(Clock::class, $clock);
        $app->container->instance(Cache::class, $cache);
        $app->container->instance(Transport::class, BoardDirectory::path() === '' ? $mail : new BoardDirectory($mail));
        // Never reach a real push service from the tests.
        $app->container->instance(PushTransport::class, $push);
        // …nor any webhook receiver, nor DNS.
        $app->container->instance(WebhookTransport::class, $webhooks);
        $app->container->instance(HostResolver::class, $webhooks);
        // …nor any site with images, videos or pages that members link to.
        $app->container->instance(ImageFetcher::class, $images ?? new RecordingImageFetcher());
        $app->container->instance(OembedLookup::class, $oembed ?? new RecordingOembedLookup());
        $app->container->instance(PageFetcher::class, $pages ?? new RecordingPageFetcher());
        // …nor IndexNow.
        $app->container->instance(IndexNowTransport::class, $indexNow ?? new RecordingIndexNowTransport());
        // …nor the developer's own log, which the system status page shows.
        $app->container->instance(Logger::class, new Logger(sys_get_temp_dir() . '/inferno-test-logs'));
        return $app;
    }
}
