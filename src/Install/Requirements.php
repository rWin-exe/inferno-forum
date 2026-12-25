<?php

declare(strict_types=1);

namespace Inferno\Install;

use Inferno\Kernel\Paths;

/**
 * What the board needs from the server, checked before installing.
 */
final readonly class Requirements
{
    /** Required extensions, with what each one is for (a phrase key). */
    private const array EXTENSIONS = [
        'ctype' => 'core', 'dom' => 'core', 'fileinfo' => 'uploads', 'gd' => 'uploads', 'intl' => 'languages',
        'mbstring' => 'core', 'openssl' => 'security', 'pdo' => 'database', 'sodium' => 'security', 'uri' => 'core',
        'zip' => 'privacy',
    ];
    /** Recommended: the board works without them, with something missing. */
    private const array RECOMMENDED = ['curl' => 'push', 'Zend OPcache' => 'speed'];

    public function __construct(private Paths $paths)
    {
    }

    /**
     * @return list<array{check: string, subject: string, ok: bool, required: bool}>
     */
    public function check(): array
    {
        $checks = [['check' => 'php', 'subject' => PHP_VERSION, 'ok' => PHP_VERSION_ID >= 80600, 'required' => true]];
        foreach (self::EXTENSIONS as $extension => $purpose) {
            $checks[] = ['check' => 'extension_' . $purpose, 'subject' => $extension, 'ok' => extension_loaded($extension), 'required' => true];
        }
        $checks[] = ['check' => 'database_driver', 'subject' => implode(', ', $this->drivers()) ?: '—', 'ok' => $this->drivers() !== [], 'required' => true];
        foreach (self::RECOMMENDED as $extension => $purpose) {
            $checks[] = ['check' => 'recommended_' . $purpose, 'subject' => $extension, 'ok' => extension_loaded($extension), 'required' => false];
        }
        // The installer writes its settings to config/ (or where INFERNO_LOCAL_CONFIG says).
        $settings = $this->paths->relative(dirname($this->paths->localConfig));
        foreach ([$settings, 'storage', 'storage/cache', 'storage/logs', 'public/data'] as $directory) {
            $path = $this->paths->absolute($directory);
            $checks[] = ['check' => 'writable', 'subject' => $directory . '/', 'ok' => is_dir($path) ? is_writable($path) : is_writable(dirname($path)), 'required' => true];
        }
        return $checks;
    }

    /**
     * @param list<array{check: string, subject: string, ok: bool, required: bool}> $checks
     */
    public static function met(array $checks): bool
    {
        return array_all($checks, static fn (array $check): bool => $check['ok'] || !$check['required']);
    }

    /**
     * Database engines whose PDO driver is available.
     *
     * @return list<string> sqlite, mysql, pgsql
     */
    public function drivers(): array
    {
        $available = class_exists(\PDO::class) ? \PDO::getAvailableDrivers() : [];
        return array_values(array_filter(['sqlite', 'mysql', 'pgsql'], static fn (string $driver): bool => in_array($driver, $available, true)));
    }
}
