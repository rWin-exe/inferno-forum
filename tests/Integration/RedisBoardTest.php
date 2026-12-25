<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Cache\Cache;
use Inferno\Cache\RedisCache;
use Inferno\Kernel\Application;
use Inferno\Security\Keyring;
use Inferno\Settings\Settings;
use Inferno\Support\Logger;
use Inferno\Tests\Support\TestRedis;

/**
 * The whole board with its cache in Redis: everything it caches survives the
 * trip, and a change made through one web server is seen by the others at once.
 */
final class RedisBoardTest extends ForumTestCase
{
    private string $prefix = '';

    protected function setUp(): void
    {
        if (!TestRedis::available()) {
            self::markTestSkipped('Set INFERNO_TEST_REDIS (host:port) to run the Redis tests.');
        }
        $this->prefix = TestRedis::prefix();
        parent::setUp();
    }

    protected function tearDown(): void
    {
        if ($this->prefix !== '') {
            $this->app()->container->get(Cache::class)->clear();
            parent::tearDown();
        }
    }

    protected function prepare(Application $app): Application
    {
        // Each application is one request on one of several web servers, all sharing the Redis.
        $app->container->instance(Cache::class, new RedisCache(TestRedis::client(), $this->prefix, $app->container->get(Keyring::class), $app->container->get(Logger::class)));
        return $app;
    }

    public function testTheBoardRunsOnRedisAndSharesChangesAtOnce(): void
    {
        $mira = $this->memberClient('Mira');
        $thread = $this->startThread($mira, 'Cached in Redis', 'Hello from Redis');
        $this->newClient()->get('/')->assertOk()->assertSee('Cached in Redis');
        $this->newClient()->get("/threads/{$thread}/cached-in-redis")->assertOk()->assertSee('Hello from Redis');

        $redis = TestRedis::client();
        self::assertNotEmpty($redis->command('KEYS', $this->prefix . '*'), 'The board keeps its cache in Redis.');

        // Settings saved through one server; the next request, on any server, has them.
        $this->app()->container->get(Settings::class)->save(['board_title' => 'Shared Title']);
        $this->newClient()->get('/')->assertOk()->assertSee('Shared Title');
        $this->adminClient()->get('/admin/system')->assertOk()->assertSee('Redis ');
    }
}
