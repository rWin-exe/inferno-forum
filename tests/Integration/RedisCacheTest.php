<?php

declare(strict_types=1);

namespace Inferno\Tests\Integration;

use Inferno\Cache\RedisCache;
use Inferno\Redis\RedisClient;
use Inferno\Redis\RedisException;
use Inferno\Security\Keyring;
use Inferno\Support\Logger;
use Inferno\Tests\Support\TestRedis;
use PHPUnit\Framework\TestCase;
use Time\Duration;

/**
 * The Redis cache against a real Redis: values and expiry, what clearing
 * touches, entries the board did not write, and Redis being away.
 */
final class RedisCacheTest extends TestCase
{
    private const string KEY = 'K7gNU3sdo+OL0wNhqoVWhr3g6s1xYv72ol/pe/Unols=';

    private string $prefix = '';
    private string $logs = '';

    protected function setUp(): void
    {
        if (!TestRedis::available()) {
            self::markTestSkipped('Set INFERNO_TEST_REDIS (host:port) to run the Redis tests.');
        }
        $this->prefix = TestRedis::prefix();
        $this->logs = sys_get_temp_dir() . '/inferno-redis-logs-' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        // tearDown also runs for a skipped test, before setUp got as far as naming anything.
        if ($this->prefix === '') {
            return;
        }
        $this->cache()->clear();
        foreach (glob($this->logs . '/inferno-*.log') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->logs);
    }

    public function testPipelinedCommandsAnswerInTheirOrderWithErrorsInPlace(): void
    {
        $redis = TestRedis::client();
        $key = $this->prefix . 'pipeline';
        try {
            $replies = $redis->pipeline([['SET', $key, 'text'], ['GET', $key], ['ZRANGE', $key, '0', '-1'], ['HSET', "{$key}:h", 'a', '1', 'b', '2'], ['HGETALL', "{$key}:h"], ['GET', "{$key}:none"]]);
            self::assertCount(6, $replies);
            self::assertSame(['OK', 'text'], [$replies[0], $replies[1]]);
            // A command Redis refuses answers with its error, and the others still answer.
            self::assertInstanceOf(RedisException::class, $replies[2]);
            self::assertStringContainsString('WRONGTYPE', $replies[2]->getMessage());
            self::assertSame([2, ['a', '1', 'b', '2'], null], [$replies[3], $replies[4], $replies[5]]);
            self::assertSame([], $redis->pipeline([]));
            // The connection is still in step.
            self::assertSame('text', $redis->command('GET', $key));
        } finally {
            $redis->command('DEL', $key, "{$key}:h");
            $redis->disconnect();
        }
    }

    public function testValuesComeBackAsTheyWereStoredAndExpire(): void
    {
        $writer = $this->cache();
        $writer->set('settings', ['title' => 'Board', 'closed' => false, 'pages' => [1, 2]], Duration::fromMinutes(5));
        $writer->set('false', false);
        $writer->set('object', new \ArrayObject(['a' => 1]));

        // The next request reads them back.
        $reader = $this->cache();
        self::assertSame(['title' => 'Board', 'closed' => false, 'pages' => [1, 2]], $reader->get('settings'));
        self::assertFalse($reader->get('false', 'default'));
        self::assertEquals(new \ArrayObject(['a' => 1]), $reader->get('object'));
        self::assertSame('default', $reader->get('missing', 'default'));

        $redis = TestRedis::client();
        self::assertThat($redis->command('TTL', $this->prefix . 'settings'), self::logicalAnd(self::greaterThan(290), self::lessThanOrEqual(300)));
        self::assertGreaterThan(29 * 86400, $redis->command('TTL', $this->prefix . 'false'), 'Without an expiry, an entry still goes after 30 days.');

        $reader->delete('settings');
        self::assertNull($this->cache()->get('settings'));

        $calls = 0;
        $compute = function () use (&$calls): int {
            return 40 + ++$calls + 1;
        };
        self::assertSame(42, $this->cache()->remember('answer', Duration::fromMinutes(1), $compute));
        self::assertSame(42, $this->cache()->remember('answer', Duration::fromMinutes(1), $compute));
        self::assertSame(1, $calls);
    }

    public function testClearingDeletesThisBoardsEntriesOnly(): void
    {
        $neighbour = TestRedis::prefix();
        $this->cache($neighbour)->set('kept', 'another board');
        $mine = $this->cache();
        for ($i = 0; $i < 1200; $i++) {
            $mine->set("entry-{$i}", $i);
        }

        $this->cache()->clear();
        $redis = TestRedis::client();
        self::assertSame([], $redis->command('KEYS', $this->prefix . '*'), 'Every page of the scan was deleted.');
        self::assertSame('another board', $this->cache($neighbour)->get('kept'));
        $this->cache($neighbour)->clear();
    }

    public function testEntriesTheBoardDidNotWriteAreIgnored(): void
    {
        $this->cache()->set('genuine', 'value');
        $redis = TestRedis::client();
        // Written by someone with access to Redis, and a genuine entry moved to another name.
        $redis->command('SET', $this->prefix . 'forged', serialize(['is_admin' => true]));
        $redis->command('SET', $this->prefix . 'moved', (string) $redis->command('GET', $this->prefix . 'genuine'));
        // Written by a board with another app key into the same place.
        new RedisCache(TestRedis::client(), $this->prefix, new Keyring(base64_encode(str_repeat('x', 32))), new Logger($this->logs))->set('foreign', 'value');

        $reader = $this->cache();
        self::assertSame('value', $reader->get('genuine'));
        foreach (['forged', 'moved', 'foreign'] as $key) {
            self::assertSame('ignored', $reader->get($key, 'ignored'), $key);
        }
        self::assertSame(3, substr_count($this->log(), 'failed its signature check'));
    }

    public function testTheBoardCarriesOnWhenRedisIsAway(): void
    {
        $away = $this->cache(client: new RedisClient('127.0.0.1', 1, timeout: 0.5));
        $away->set('key', 'value');
        $away->delete('other');
        $away->clear();

        $next = $this->cache(client: new RedisClient('127.0.0.1', 1, timeout: 0.5));
        self::assertSame('default', $next->get('key', 'default'));
        self::assertSame(7, $next->remember('computed', null, static fn (): int => 7));
        self::assertSame(2, substr_count($this->log(), 'runs without its Redis cache'), 'One warning per request.');
        self::assertStringContainsString('127.0.0.1:1 cannot be reached', $this->log());
    }

    public function testWrongCredentialsAreReportedWithoutTheSecret(): void
    {
        self::assertMatchesRegularExpression('/^Redis \d+\.\d+\.\d+, /', $this->cache()->describe());
        try {
            $this->cache(client: TestRedis::client('not-the-password'))->describe();
            self::fail('A wrong password must not be accepted.');
        } catch (RedisException $e) {
            self::assertStringNotContainsString('not-the-password', $e->getMessage());
            self::assertStringContainsString('Redis answered', $e->getMessage());
        }
    }

    private function cache(?string $prefix = null, ?RedisClient $client = null): RedisCache
    {
        return new RedisCache($client ?? TestRedis::client(), $prefix ?? $this->prefix, new Keyring(self::KEY), new Logger($this->logs));
    }

    private function log(): string
    {
        return implode('', array_map(static fn (string $file): string => (string) file_get_contents($file), glob($this->logs . '/*.log') ?: []));
    }
}
