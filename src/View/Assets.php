<?php

declare(strict_types=1);

namespace Inferno\View;

use Inferno\Support\PhpFile;

/**
 * Fingerprinted asset URLs ("?v=<content hash>") so static files can be
 * served with far-future immutable cache headers.
 */
final class Assets
{
    /** @var array<string, array{0: int, 1: string}>|null path => [mtime, hash] */
    private ?array $manifest = null;
    private bool $dirty = false;

    public function __construct(
        private readonly string $publicPath,
        private readonly string $manifestFile,
        private readonly bool $checkFreshness,
        private readonly string $basePath = '',
    ) {
    }

    public function url(string $path): string
    {
        $path = ltrim($path, '/');
        $this->manifest ??= $this->loadManifest();
        $entry = $this->manifest[$path] ?? null;

        if ($entry === null || $this->checkFreshness) {
            $file = $this->publicPath . '/assets/' . $path;
            $mtime = is_file($file) ? (filemtime($file) ?: 0) : 0;
            if ($entry === null || $entry[0] !== $mtime) {
                $hash = $mtime === 0 ? '0' : substr(hash_file('xxh128', $file) ?: '0', 0, 12);
                $entry = $this->manifest[$path] = [$mtime, $hash];
                $this->dirty = true;
            }
        }

        return $this->basePath . '/assets/' . $path . '?v=' . $entry[1];
    }

    /**
     * Import map entries pinning every ES module in a directory to its
     * fingerprinted URL: relative imports between modules resolve to the
     * plain URL, which the map then redirects, so they are cache-busted too.
     *
     * @return array<string, string> plain URL => fingerprinted URL
     */
    public function moduleMap(string $directory = 'js/modules'): array
    {
        $directory = trim($directory, '/');
        $map = [];
        foreach (glob($this->publicPath . '/assets/' . $directory . '/*.js') ?: [] as $file) {
            $path = $directory . '/' . basename($file);
            $map[$this->basePath . '/assets/' . $path] = $this->url($path);
        }
        return $map;
    }

    public function __destruct()
    {
        // This is late: a cache directory that was removed meanwhile stays removed.
        if ($this->dirty && $this->manifest !== null && is_dir(dirname($this->manifestFile))) {
            try {
                PhpFile::cache($this->manifestFile, $this->manifest);
            } catch (\Throwable) {
                // Best effort: an unwritable cache only costs re-hashing.
            }
        }
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    private function loadManifest(): array
    {
        if (is_file($this->manifestFile)) {
            $data = PhpFile::load($this->manifestFile);
            if (is_array($data)) {
                $manifest = [];
                foreach ($data as $path => $entry) {
                    if (is_string($path) && is_array($entry) && is_int($entry[0] ?? null) && is_string($entry[1] ?? null)) {
                        $manifest[$path] = [$entry[0], $entry[1]];
                    }
                }
                return $manifest;
            }
        }
        return [];
    }
}
