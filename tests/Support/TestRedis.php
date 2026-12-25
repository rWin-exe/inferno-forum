<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Redis\RedisClient;

/**
 * The Redis the tests may use, given as INFERNO_TEST_REDIS (host:port) and
 * INFERNO_TEST_REDIS_PASSWORD. Without it, the tests that need Redis are skipped.
 */
final class TestRedis
{
    public static function available(): bool
    {
        return (getenv('INFERNO_TEST_REDIS') ?: '') !== '';
    }

    public static function client(string $password = ''): RedisClient
    {
        [$host, $port] = explode(':', (string) getenv('INFERNO_TEST_REDIS') . ':6379');
        return new RedisClient($host, (int) $port, password: $password !== '' ? $password : (getenv('INFERNO_TEST_REDIS_PASSWORD') ?: ''), timeout: 2.0);
    }

    /** A key prefix of a test's own, so tests never see each other's keys. */
    public static function prefix(): string
    {
        return 'inferno-test-' . bin2hex(random_bytes(5)) . ':';
    }
}
