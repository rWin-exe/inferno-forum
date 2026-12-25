<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\Kernel\Application;

/**
 * A throwaway installation directory for tests of what happens before and
 * around the board itself (installing, updating): its own config/, storage/
 * and public/data/, with the code, templates and migrations of the
 * repository linked in. Migrations are linked one by one, so a test can add
 * one of its own.
 */
trait TemporaryInstallation
{
    private string $base = '';
    /** @var array<string, string> */
    private array $cookies = [];

    private function createInstallation(): void
    {
        $root = dirname(__DIR__, 2);
        $this->base = sys_get_temp_dir() . '/inferno-test-' . bin2hex(random_bytes(6));
        foreach (['config', 'database/migrations', 'public/data', 'storage/cache', 'storage/logs'] as $directory) {
            mkdir($this->base . '/' . $directory, 0o777, true);
        }
        foreach (glob($root . '/config/*.php') ?: [] as $file) {
            if (basename($file) !== 'local.php') {
                copy($file, $this->base . '/config/' . basename($file));
            }
        }
        foreach (['src', 'resources', 'public/assets'] as $shared) {
            symlink($root . '/' . $shared, $this->base . '/' . $shared);
        }
        foreach (glob($root . '/database/migrations/*.php') ?: [] as $migration) {
            symlink($migration, $this->base . '/database/migrations/' . basename($migration));
        }
    }

    private function removeInstallation(): void
    {
        if ($this->base !== '') {
            self::removeTree($this->base);
        }
    }

    /**
     * A request as a browser sends it, with the cookies it was given.
     *
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    private function request(string $method, string $uri = '/', array $data = [], array $headers = [], ?Application $app = null): Response
    {
        if ($method === 'POST') {
            $data['_token'] ??= $this->cookies['inferno_setup'] ?? '';
        }
        $response = ($app ?? new Application($this->base))->handle(Request::create($method, $uri, $data, $headers, $this->cookies));
        foreach ($response->cookies as $cookie) {
            $this->cookies[$cookie->name] = $cookie->value;
        }
        return $response;
    }

    /** Deletes a directory tree; links are removed, never followed. */
    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
