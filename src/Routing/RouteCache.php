<?php

declare(strict_types=1);

namespace Inferno\Routing;

use Inferno\Support\Files;
use Inferno\Support\PhpFile;
use Inferno\Support\Value;
use Throwable;

/**
 * Discovers controllers under src/ (and in the src/ of extensions that run)
 * and caches the compiled route table as a PHP file (served from OPcache
 * shared memory in production).
 */
final class RouteCache
{
    /**
     * @param array<string, array{0: string, 1: string}> $extensions id => [src directory, namespace] of the extensions
     *        whose controllers add routes, in this order; the cache file must be named for this set
     */
    public function __construct(
        private readonly string $sourceDirectory,
        private readonly string $cacheFile,
        private readonly bool $checkFreshness,
        private readonly array $extensions = [],
    ) {
    }

    /**
     * The same board's routes with these extensions' (for checking them; nothing is cached).
     *
     * @param array<string, array{0: string, 1: string}> $extensions
     */
    public function withExtensions(array $extensions): self
    {
        return new self($this->sourceDirectory, $this->cacheFile, $this->checkFreshness, $extensions);
    }

    /**
     * @return array<string, mixed>
     */
    public function load(): array
    {
        if (is_file($this->cacheFile) && (!$this->checkFreshness || !$this->isStale())) {
            $table = PhpFile::load($this->cacheFile);
            if (is_array($table)) {
                return Value::map($table);
            }
        }

        $table = $this->compile();
        PhpFile::cache($this->cacheFile, $table);
        return $table;
    }

    /**
     * Compiles the table without caching it. The board's routes come first;
     * an extension whose routes clash with them or with another extension's
     * (the same name, or the same fixed address) is left out, and
     * $table['skipped'] says why: its other parts still work.
     *
     * @return array<string, mixed>
     */
    public function compile(): array
    {
        $compiler = new RouteCompiler();
        $routes = $compiler->routes($this->discover());
        $skipped = [];
        foreach ($this->extensions as $id => [$directory, $namespace]) {
            try {
                $theirs = $compiler->routes($this->discoverIn($directory, $namespace));
                $compiler->build([...$routes, ...$theirs]);
                $routes = [...$routes, ...$theirs];
            } catch (Throwable $e) {
                $skipped[$id] = $e->getMessage();
            }
        }
        $table = $compiler->build($routes);
        $table['skipped'] = $skipped;
        return $table;
    }

    public function clear(): void
    {
        @unlink($this->cacheFile);
    }

    /**
     * @return list<class-string>
     */
    public function discover(): array
    {
        return $this->discoverIn($this->sourceDirectory, 'Inferno\\');
    }

    /**
     * Controllers are classes named *Controller in a Controller directory,
     * in the file their name gives (PSR-4).
     *
     * @return list<class-string>
     */
    private function discoverIn(string $directory, string $namespace): array
    {
        $classes = [];
        foreach ($this->controllerFiles($directory) as $file) {
            $relative = substr($file, strlen($directory) + 1, -4);
            $class = $namespace . str_replace('/', '\\', $relative);
            if (class_exists($class)) {
                $classes[] = $class;
            }
        }
        sort($classes);
        return $classes;
    }

    private function isStale(): bool
    {
        $cachedAt = filemtime($this->cacheFile) ?: 0;
        $files = $this->controllerFiles($this->sourceDirectory);
        foreach ($this->extensions as [$directory]) {
            $files = [...$files, ...$this->controllerFiles($directory)];
        }
        // ">=" because modification times have one-second resolution.
        return array_any($files, static fn (string $f): bool => (filemtime($f) ?: 0) >= $cachedAt);
    }

    /**
     * @return list<string>
     */
    private function controllerFiles(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $files = [];
        foreach (Files::below($directory) as $file) {
            $path = $file->getPathname();
            // On Windows, "\" separates the directories in it.
            if (str_ends_with($path, 'Controller.php') && str_contains(strtr($path, '\\', '/'), '/Controller/')) {
                $files[] = $path;
            }
        }
        return $files;
    }
}
