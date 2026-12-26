<?php

declare(strict_types=1);

namespace Inferno\Media;

use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Paths;
use Inferno\Support\Files;
use SplFileInfo;

/**
 * Images the proxy fetched, and its failures, on disk: one file with the
 * bytes and one with what is known about them, named after a hash of the
 * address. Images are fetched again after a week (a stale copy is served if
 * the site is gone by then), failures after ten minutes. Entries not fetched
 * for a month are removed, and the oldest go first when the cache outgrows
 * its limit.
 */
final class ImageProxyCache
{
    public const int FRESH_SECONDS = 7 * 86400;
    public const int FAILURE_SECONDS = 600;
    public const int EVICT_SECONDS = 30 * 86400;
    private const int PRUNE_INTERVAL = 3600;
    private const int SLOTS = 8;

    private readonly string $directory;

    public function __construct(
        Paths $paths,
        private readonly Clock $clock,
        #[FromConfig('images.proxy_path')] string $path = 'storage/image-proxy',
        #[FromConfig('images.proxy_cache_mb')] private readonly int $limitMb = 1024,
    ) {
        $this->directory = rtrim($paths->absolute($path), '/');
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * What the cache knows about an address.
     *
     * @return array{type: ?string, status: int, fetched_at: int, size: int, etag: string, file: string}|null
     */
    public function find(string $url): ?array
    {
        $paths = $this->paths($url);
        $json = @file_get_contents($paths['meta']);
        $meta = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($meta) || !is_int($meta['fetched_at'] ?? null) || !is_int($meta['status'] ?? null)) {
            return null;
        }
        $type = is_string($meta['type'] ?? null) ? $meta['type'] : null;
        if ($type !== null && !is_file($paths['data'])) {
            return null;
        }
        return [
            'type' => $type,
            'status' => $meta['status'],
            'fetched_at' => $meta['fetched_at'],
            'size' => is_int($meta['size'] ?? null) ? $meta['size'] : 0,
            'etag' => is_string($meta['etag'] ?? null) ? $meta['etag'] : '',
            'file' => $paths['data'],
        ];
    }

    /**
     * @param array{type: ?string, fetched_at: int} $entry
     */
    public function isFresh(array $entry): bool
    {
        $age = $this->clock->timestamp() - $entry['fetched_at'];
        return $age < ($entry['type'] !== null ? self::FRESH_SECONDS : self::FAILURE_SECONDS);
    }

    /**
     * @return array{type: ?string, status: int, fetched_at: int, size: int, etag: string, file: string}
     */
    public function store(string $url, RemoteImage $image): array
    {
        $paths = $this->paths($url);
        $this->write($paths['data'], $image->body);
        $entry = [
            'type' => $image->type,
            'status' => 200,
            'fetched_at' => $this->clock->timestamp(),
            'size' => strlen($image->body),
            'etag' => '"' . substr(hash('sha256', $image->body), 0, 32) . '"',
        ];
        $this->write($paths['meta'], (string) json_encode($entry));
        return [...$entry, 'file' => $paths['data']];
    }

    /** Remembers that an address gave no image, so it is not asked again for a while; a copy from before stays. */
    public function storeFailure(string $url, int $status): void
    {
        $paths = $this->paths($url);
        $previous = $this->find($url);
        if ($previous !== null && $previous['type'] !== null) {
            // Keep the old image, but try the site again only after the failure period.
            $this->write($paths['meta'], (string) json_encode([
                'type' => $previous['type'], 'status' => 200, 'size' => $previous['size'], 'etag' => $previous['etag'],
                'fetched_at' => $this->clock->timestamp() - self::FRESH_SECONDS + self::FAILURE_SECONDS,
            ]));
            return;
        }
        $this->write($paths['meta'], (string) json_encode(['type' => null, 'status' => $status, 'fetched_at' => $this->clock->timestamp()]));
    }

    /**
     * Holds the address while one request fetches it; others wait here and
     * then find the result in the cache. Released when the handle closes.
     *
     * @return resource|null
     */
    public function lock(string $url)
    {
        $paths = $this->paths($url);
        $this->ensureDirectory(dirname($paths['lock']));
        $handle = @fopen($paths['lock'], 'c');
        if ($handle === false) {
            return null;
        }
        flock($handle, LOCK_EX);
        @touch($paths['lock'], $this->clock->timestamp());
        return $handle;
    }

    /**
     * One of a few places for a fetch, so that a page full of new images
     * cannot occupy every PHP worker; waits up to $seconds for one.
     *
     * @return resource|null null when all are taken
     */
    public function slot(float $seconds = 10.0)
    {
        $this->ensureDirectory($this->directory);
        $until = microtime(true) + $seconds;
        do {
            for ($i = 0; $i < self::SLOTS; $i++) {
                $handle = @fopen($this->directory . "/slot-{$i}.lock", 'c');
                if ($handle !== false && flock($handle, LOCK_EX | LOCK_NB)) {
                    return $handle;
                }
                if ($handle !== false) {
                    fclose($handle);
                }
            }
            usleep(100_000);
        } while (microtime(true) < $until);
        return null;
    }

    /**
     * Removes entries not fetched for a month, then the oldest while the
     * cache is over its limit (down to 90 % of it). Runs at most hourly
     * unless forced.
     */
    public function prune(bool $force = false): int
    {
        $marker = $this->directory . '/.pruned';
        $now = $this->clock->timestamp();
        if (!is_dir($this->directory) || (!$force && is_file($marker) && (int) @filemtime($marker) > $now - self::PRUNE_INTERVAL)) {
            return 0;
        }
        @touch($marker, $now);

        $removed = 0;
        $entries = [];
        foreach ($this->files() as $file) {
            $name = $file->getFilename();
            $age = $now - $file->getMTime();
            if (str_ends_with($name, '.tmp')) {
                // Left behind by a write that was interrupted.
                if ($age > 3600 && @unlink($file->getPathname())) {
                    $removed++;
                }
                continue;
            }
            if (!preg_match('/^[0-9a-f]{64}(\.json|\.lock)?$/', $name, $m)) {
                continue;
            }
            if (($m[1] ?? '') === '.lock') {
                if ($age > 86400 && @unlink($file->getPathname())) {
                    $removed++;
                }
                continue;
            }
            if ($age > self::EVICT_SECONDS) {
                if (@unlink($file->getPathname())) {
                    $removed++;
                }
                continue;
            }
            $entries[] = ['path' => $file->getPathname(), 'size' => $file->getSize(), 'at' => $file->getMTime()];
        }

        $limit = $this->limitMb * 1024 * 1024;
        $total = array_sum(array_column($entries, 'size'));
        if ($total > $limit) {
            usort($entries, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
            foreach ($entries as $entry) {
                if ($total <= $limit * 0.9) {
                    break;
                }
                if (@unlink($entry['path'])) {
                    $total -= $entry['size'];
                    $removed++;
                }
            }
        }
        return $removed;
    }

    /**
     * @return array{images: int, bytes: int}
     */
    public function usage(): array
    {
        $images = 0;
        $bytes = 0;
        foreach ($this->files() as $file) {
            if (preg_match('/^[0-9a-f]{64}$/', $file->getFilename()) === 1) {
                $images++;
                $bytes += $file->getSize();
            }
        }
        return ['images' => $images, 'bytes' => $bytes];
    }

    /**
     * @return iterable<SplFileInfo>
     */
    private function files(): iterable
    {
        return Files::below($this->directory);
    }

    /**
     * @return array{data: string, meta: string, lock: string}
     */
    private function paths(string $url): array
    {
        $key = hash('sha256', $url);
        $base = $this->directory . '/' . substr($key, 0, 2) . '/' . $key;
        return ['data' => $base, 'meta' => $base . '.json', 'lock' => $base . '.lock'];
    }

    private function write(string $path, string $contents): void
    {
        $this->ensureDirectory(dirname($path));
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($temporary, $contents) === false || !@Files::replace($temporary, $path)) {
            @unlink($temporary);
            throw new ImageProxyException('The image cache cannot be written: ' . dirname($path), 503);
        }
        // The board's clock decides what is old (prune() compares modification times with it).
        @touch($path, $this->clock->timestamp());
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new ImageProxyException('The image cache directory cannot be created: ' . $directory, 503);
        }
    }
}
