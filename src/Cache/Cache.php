<?php

declare(strict_types=1);

namespace Inferno\Cache;

use Closure;
use Time\Duration;

interface Cache
{
    public function get(string $key, mixed $default = null): mixed;

    /** A null $ttl means "until explicitly deleted". */
    public function set(string $key, mixed $value, ?Duration $ttl = null): void;

    public function delete(string $key): void;

    /**
     * @template T
     * @param Closure(): T $compute
     * @return T
     */
    public function remember(string $key, ?Duration $ttl, Closure $compute): mixed;

    public function clear(): void;
}
