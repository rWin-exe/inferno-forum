<?php

declare(strict_types=1);

namespace Inferno\Support;

use RuntimeException;

/**
 * Atomically writes PHP files returning var_export()ed data, so that cached
 * structures are loaded from OPcache instead of being unserialised.
 *
 * write() and writeRaw() leave the file as asked or throw. cache() and
 * cacheRaw() are for what the board can work out again: Windows does not
 * replace a file that another process has open, and a page must not fail
 * for that. load() reads what others may be replacing.
 */
final class PhpFile
{
    private const int PREPARE_ATTEMPTS = 5;
    /** A visitor waits meanwhile, and the page has what it needs. */
    private const float CACHE_SECONDS = 0.3;

    /**
     * @param int $mode the file's permissions (0640 for secrets)
     */
    public static function write(string $file, mixed $data, int $mode = 0o664): void
    {
        self::writeRaw($file, self::export($data), $mode);
    }

    public static function writeRaw(string $file, string $code, int $mode = 0o664): void
    {
        $temp = self::prepare($file, $code, $mode);
        if (!Files::replace($temp, $file)) {
            @unlink($temp);
            throw new RuntimeException("Cannot move cache file into place: {$file}");
        }
        self::forgetCompiled($file);
    }

    /**
     * @return bool false when Windows kept the file that was there (see cacheRaw())
     */
    public static function cache(string $file, mixed $data): bool
    {
        return self::cacheRaw($file, self::export($data));
    }

    /**
     * A directory that cannot be written to is an error here as well: the
     * board would work everything out for every page, and nobody would know.
     *
     * @return bool false when Windows kept the file that was there, which may be older than $code
     */
    public static function cacheRaw(string $file, string $code): bool
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            // Nothing but a broken installation keeps a file from being replaced here.
            self::writeRaw($file, $code);
            return true;
        }
        for ($attempt = 1; ; $attempt++) {
            try {
                $temp = @self::prepare($file, $code, 0o664);
                break;
            } catch (RuntimeException $e) {
                // After an update several requests may empty the directory at once, and one takes along what another begins.
                if ($attempt === self::PREPARE_ATTEMPTS) {
                    throw $e;
                }
                usleep(10_000);
            }
        }
        if (!@Files::replace($temp, $file, self::CACHE_SECONDS)) {
            @unlink($temp);
            return false;
        }
        self::forgetCompiled($file);
        return true;
    }

    /**
     * What the file returns, as with require. Windows may not open a file at
     * the moment another process replaces it, so it is tried again there.
     */
    public static function load(string $file): mixed
    {
        $until = hrtime(true) + self::CACHE_SECONDS * 1e9;
        while (PHP_OS_FAMILY === 'Windows' && hrtime(true) < $until) {
            $data = @include $file;
            if ($data !== false) {
                return $data;
            }
            usleep(10_000);
        }
        return require $file;
    }

    private static function export(mixed $data): string
    {
        return '<?php return ' . var_export($data, true) . ";\n";
    }

    /** Writes the code to a file next to the one it is for. */
    private static function prepare(string $file, string $code, int $mode): string
    {
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create directory {$directory}");
        }

        $temp = $directory . '/.' . basename($file) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        // Created empty and given its permissions first: secrets are never readable for others, not even briefly.
        if (!@touch($temp)) {
            throw new RuntimeException("Cannot write {$temp}");
        }
        @chmod($temp, $mode);
        if (file_put_contents($temp, $code, LOCK_EX) === false) {
            @unlink($temp);
            throw new RuntimeException("Cannot write {$temp}");
        }
        return $temp;
    }

    /** The file is read again the next time, not taken from OPcache. */
    public static function forgetCompiled(string $file): void
    {
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
    }
}
