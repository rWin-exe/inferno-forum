<?php

declare(strict_types=1);

namespace Inferno\Cache;

use Closure;
use Inferno\Kernel\Clock;
use Inferno\Support\PhpFile;
use Override;
use Time\Duration;

/**
 * Cache persisted as PHP files. Arrays and scalars are written with
 * var_export() and therefore served straight from OPcache shared memory —
 * the fastest storage available without an external daemon. Values that
 * cannot be exported (arbitrary objects) fall back to serialize().
 */
final class FileCache implements Cache
{
    /** @var array<string, array{0: int, 1: mixed}> */
    private array $memo = [];

    public function __construct(
        private readonly string $directory,
        private readonly Clock $clock,
    ) {
    }

    #[Override]
    public function get(string $key, mixed $default = null): mixed
    {
        $entry = $this->memo[$key] ?? $this->read($key);
        if ($entry === null) {
            return $default;
        }
        if ($entry[0] !== 0 && $entry[0] <= $this->clock->timestamp()) {
            unset($this->memo[$key]);
            return $default;
        }
        $this->memo[$key] = $entry;
        return $entry[1];
    }

    #[Override]
    public function set(string $key, mixed $value, ?Duration $ttl = null): void
    {
        $expires = $ttl === null ? 0 : $this->clock->timestamp() + max(1, $ttl->seconds);
        $this->memo[$key] = [$expires, $value];

        $code = self::exportable($value)
            ? '<?php return [' . $expires . ', ' . var_export($value, true) . "];\n"
            : '<?php return [' . $expires . ', \unserialize(' . var_export(serialize($value), true) . ")];\n";
        $path = $this->path($key);
        if (!PhpFile::cacheRaw($path, $code)) {
            // The value before this one is still there. Without any, the next request works it out anew.
            $this->remove($path);
        }
    }

    #[Override]
    public function delete(string $key): void
    {
        unset($this->memo[$key]);
        $this->remove($this->path($key));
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
        $this->memo = [];
        foreach (glob($this->directory . '/*.php') ?: [] as $file) {
            @unlink($file);
        }
    }

    /**
     * @return array{0: int, 1: mixed}|null
     */
    private function read(string $key): ?array
    {
        $path = $this->path($key);
        if (!is_file($path)) {
            return null;
        }
        $entry = @include $path;
        return is_array($entry) && count($entry) === 2 && is_int($entry[0] ?? null) && array_key_exists(1, $entry)
            ? [$entry[0], $entry[1]]
            : null;
    }

    private function remove(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($path, true);
            }
        }
    }

    private function path(string $key): string
    {
        $safe = preg_replace('/[^a-z0-9_.-]/i', '_', $key) ?? 'key';
        return $this->directory . '/' . substr($safe, 0, 80) . '.' . substr(hash('xxh128', $key), 0, 12) . '.php';
    }

    private static function exportable(mixed $value): bool
    {
        if (is_scalar($value) || $value === null || $value instanceof \UnitEnum) {
            return true;
        }
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $item) {
            if (!self::exportable($item)) {
                return false;
            }
        }
        return true;
    }
}
