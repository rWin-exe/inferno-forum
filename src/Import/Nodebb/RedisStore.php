<?php

declare(strict_types=1);

namespace Inferno\Import\Nodebb;

use Inferno\Redis\RedisClient;
use Inferno\Redis\RedisException;
use Override;

/**
 * NodeBB's data in Redis, where it keeps each object, set and sorted set
 * under its own key. Reads a batch of keys in one round trip.
 */
final readonly class RedisStore implements NodebbStore
{
    private const int CHUNK = 500;

    public function __construct(private RedisClient $redis)
    {
    }

    #[Override]
    public function hashes(array $keys): array
    {
        $found = [];
        foreach ($this->each($keys, static fn (string $key): array => ['HGETALL', $key]) as $key => $reply) {
            if (is_array($reply) && $reply !== []) {
                $found[$key] = self::pairs($reply);
            }
        }
        return $found;
    }

    #[Override]
    public function sorted(array $keys): array
    {
        $found = [];
        foreach ($this->each($keys, static fn (string $key): array => ['ZRANGE', $key, '0', '-1', 'WITHSCORES']) as $key => $reply) {
            if (!is_array($reply) || $reply === []) {
                continue;
            }
            foreach (array_chunk($reply, 2) as $pair) {
                $found[$key][] = [is_string($pair[0]) ? $pair[0] : '', is_numeric($pair[1] ?? null) ? (float) $pair[1] : 0.0];
            }
        }
        return $found;
    }

    #[Override]
    public function members(array $keys): array
    {
        $types = [];
        foreach ($this->each($keys, static fn (string $key): array => ['TYPE', $key]) as $key => $reply) {
            if ($reply === 'set' || $reply === 'zset') {
                $types[$key] = $reply;
            }
        }
        $found = [];
        foreach ($this->each(array_keys($types), static fn (string $key): array => $types[$key] === 'set' ? ['SMEMBERS', $key] : ['ZRANGE', $key, '0', '-1']) as $key => $reply) {
            if (is_array($reply) && $reply !== []) {
                $found[$key] = array_values(array_filter($reply, is_string(...)));
            }
        }
        return $found;
    }

    #[Override]
    public function value(string $key): ?string
    {
        try {
            $value = $this->redis->command('GET', $key);
        } catch (RedisException $e) {
            if ($e->connectionLost) {
                throw $e;
            }
            return null;
        }
        return is_string($value) ? $value : null;
    }

    #[Override]
    public function describe(): string
    {
        return 'Redis at ' . $this->redis->address();
    }

    /**
     * The replies to one command per key, in batches; keys of another type than the command reads are left out.
     *
     * @param list<string> $keys
     * @param \Closure(string): list<string> $command
     * @return \Generator<string, string|int|list<mixed>|null>
     */
    private function each(array $keys, \Closure $command): \Generator
    {
        foreach (array_chunk(array_values(array_unique($keys)), self::CHUNK) as $chunk) {
            $replies = $this->redis->pipeline(array_map($command, $chunk));
            foreach ($chunk as $index => $key) {
                $reply = $replies[$index] ?? null;
                if (!$reply instanceof RedisException) {
                    yield $key => $reply;
                }
            }
        }
    }

    /**
     * @param list<mixed> $flat field, value, field, value, …
     * @return array<string, string>
     */
    private static function pairs(array $flat): array
    {
        $fields = [];
        foreach (array_chunk($flat, 2) as $pair) {
            if (is_string($pair[0]) && is_string($pair[1] ?? null)) {
                $fields[$pair[0]] = $pair[1];
            }
        }
        return $fields;
    }
}
