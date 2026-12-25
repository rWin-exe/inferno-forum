<?php

declare(strict_types=1);

namespace Inferno\Cache;

use Closure;
use Inferno\Kernel\Clock;
use Inferno\Kernel\SystemClock;
use Override;
use Time\Duration;

/**
 * Process-local cache (tests, CLI, or as a per-request memo).
 */
final class ArrayCache implements Cache
{
    /** @var array<string, array{0: int, 1: mixed}> */
    private array $items = [];

    public function __construct(private readonly Clock $clock = new SystemClock())
    {
    }

    #[Override]
    public function get(string $key, mixed $default = null): mixed
    {
        $item = $this->items[$key] ?? null;
        if ($item === null || ($item[0] !== 0 && $item[0] <= $this->clock->timestamp())) {
            return $default;
        }
        return $item[1];
    }

    #[Override]
    public function set(string $key, mixed $value, ?Duration $ttl = null): void
    {
        $this->items[$key] = [$ttl === null ? 0 : $this->clock->timestamp() + max(1, $ttl->seconds), $value];
    }

    #[Override]
    public function delete(string $key): void
    {
        unset($this->items[$key]);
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

    #[Override]
    public function clear(): void
    {
        $this->items = [];
    }
}
