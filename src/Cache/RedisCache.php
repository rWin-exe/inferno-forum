<?php

declare(strict_types=1);

namespace Inferno\Cache;

use Closure;
use Inferno\Redis\RedisClient;
use Inferno\Redis\RedisException;
use Inferno\Security\Keyring;
use Inferno\Support\Logger;
use Inferno\Support\Value;
use Override;
use Time\Duration;

/**
 * The cache in Redis, shared by all web servers of a board: what one server
 * changes (settings, the version of the guest pages) the others see at once.
 *
 * Every entry is signed with a key derived from app.key and bound to its
 * name, so a value that someone else wrote to Redis, or moved from another
 * key, is ignored rather than unserialized. When Redis cannot be reached the
 * board carries on without the cache: reads miss, writes are dropped, and a
 * warning is logged once per request.
 */
final class RedisCache implements Cache
{
    private const int SIGNATURE_BYTES = 32;
    /** Entries without an expiry still go eventually, so keys of old versions cannot pile up. */
    private const int LONGEST_SECONDS = 30 * 86400;

    /** @var array<string, mixed> values read or written during this request */
    private array $memo = [];
    private bool $unavailable = false;

    public function __construct(
        private readonly RedisClient $redis,
        private readonly string $prefix,
        private readonly Keyring $keyring,
        private readonly Logger $logger,
    ) {
    }

    #[Override]
    public function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }
        $payload = $this->call('GET', $this->prefix . $key);
        if (!is_string($payload)) {
            return $default;
        }
        $data = substr($payload, self::SIGNATURE_BYTES);
        if (strlen($payload) < self::SIGNATURE_BYTES || !hash_equals($this->signature($key, $data), substr($payload, 0, self::SIGNATURE_BYTES))) {
            $this->logger->warning("A cache entry in Redis failed its signature check and was ignored: {$this->prefix}{$key}");
            return $default;
        }
        return $this->memo[$key] = unserialize($data);
    }

    #[Override]
    public function set(string $key, mixed $value, ?Duration $ttl = null): void
    {
        $this->memo[$key] = $value;
        $data = serialize($value);
        $seconds = $ttl === null ? self::LONGEST_SECONDS : max(1, $ttl->seconds);
        $this->call('SET', $this->prefix . $key, $this->signature($key, $data) . $data, 'EX', (string) $seconds);
    }

    #[Override]
    public function delete(string $key): void
    {
        unset($this->memo[$key]);
        $this->call('DEL', $this->prefix . $key);
    }

    #[Override]
    public function remember(string $key, ?Duration $ttl, Closure $compute): mixed
    {
        $miss = new \stdClass();
        $value = $this->get($key, $miss);
        if ($value !== $miss) {
            return $value;
        }
        $value = $compute();
        $this->set($key, $value, $ttl);
        return $value;
    }

    /** Deletes this board's entries (those under its prefix), and nothing else in Redis. */
    #[Override]
    public function clear(): void
    {
        $this->memo = [];
        $pattern = addcslashes($this->prefix, '*?[]\\') . '*';
        $cursor = '0';
        do {
            $reply = $this->call('SCAN', $cursor, 'MATCH', $pattern, 'COUNT', '500');
            if (!is_array($reply) || count($reply) !== 2 || !is_array($reply[1])) {
                return;
            }
            [$cursor, $keys] = [Value::string($reply[0]), Value::strings($reply[1])];
            if ($keys !== []) {
                $this->call('DEL', ...$keys);
            }
        } while ($cursor !== '0');
    }

    /**
     * The Redis version and address, for the system status.
     *
     * @throws RedisException when Redis cannot be reached
     */
    public function describe(): string
    {
        $info = $this->redis->command('INFO', 'server');
        $info = is_string($info) ? $info : '';
        $version = preg_match('/^redis_version:(\S+)/m', $info, $m) === 1 ? $m[1] : '?';
        return "Redis {$version}, {$this->redis->address()}";
    }

    private function signature(string $key, string $data): string
    {
        return $this->keyring->mac('cache', $this->prefix . $key . "\0" . $data);
    }

    /**
     * @return string|int|list<mixed>|null null also when Redis is not available
     */
    private function call(string ...$arguments): string|int|array|null
    {
        if ($this->unavailable) {
            return null;
        }
        try {
            return $this->redis->command(...$arguments);
        } catch (RedisException $e) {
            // One warning per request; the rest of it runs without the cache rather than waiting on Redis again.
            $this->unavailable = true;
            $this->logger->warning('The board runs without its Redis cache for now: ' . $e->getMessage());
            return null;
        }
    }
}
