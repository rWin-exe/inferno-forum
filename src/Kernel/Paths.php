<?php

declare(strict_types=1);

namespace Inferno\Kernel;

/**
 * Well-known filesystem locations of an installation.
 */
final readonly class Paths
{
    public string $base;
    /** The installation's own settings (application key, address, database), written by the installer. */
    public string $localConfig;

    /**
     * @param ?string $localConfig where those settings are kept, if not in config/local.php;
     *        the container image keeps them with the board's data (INFERNO_LOCAL_CONFIG)
     */
    public function __construct(string $base, ?string $localConfig = null)
    {
        $this->base = rtrim($base, '/');
        $this->localConfig = $localConfig !== null && $localConfig !== '' ? $this->absolute($localConfig) : $this->config('local.php');
    }

    public function base(string $path = ''): string
    {
        return $this->join($this->base, $path);
    }

    public function config(string $path = ''): string
    {
        return $this->join($this->base . '/config', $path);
    }

    public function storage(string $path = ''): string
    {
        return $this->join($this->base . '/storage', $path);
    }

    public function cache(string $path = ''): string
    {
        return $this->join($this->base . '/storage/cache', $path);
    }

    public function public(string $path = ''): string
    {
        return $this->join($this->base . '/public', $path);
    }

    public function resources(string $path = ''): string
    {
        return $this->join($this->base . '/resources', $path);
    }

    /**
     * A path from the configuration: as given when it is absolute (or no
     * file at all, like SQLite's ":memory:"), otherwise taken from the
     * installation directory. PHP-FPM, cron and the command line each start
     * in a different working directory.
     */
    public function absolute(string $path): string
    {
        if ($path === '' || $path === ':memory:' || str_starts_with($path, '/') || str_starts_with($path, 'file:')
            || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1) {
            return $path;
        }
        return $this->base($path);
    }

    /**
     * A path as people read it: from the installation directory when it is
     * inside it ("storage/config/local.php"), otherwise as it is.
     */
    public function relative(string $path): string
    {
        return str_starts_with($path, $this->base . '/') ? substr($path, strlen($this->base) + 1) : $path;
    }

    /**
     * Whether a directory is another one or somewhere below it. Both as
     * realpath() gives them, which separates directories with "\" on Windows.
     */
    public static function within(string $directory, string $parent): bool
    {
        [$directory, $parent] = array_map(static fn (string $path): string => rtrim(strtr($path, '\\', '/'), '/') . '/', [$directory, $parent]);
        return str_starts_with($directory, $parent);
    }

    private function join(string $root, string $path): string
    {
        return $path === '' ? $root : $root . '/' . ltrim($path, '/');
    }
}
