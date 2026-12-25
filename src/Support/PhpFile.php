<?php

declare(strict_types=1);

namespace Inferno\Support;

use RuntimeException;

/**
 * Atomically writes PHP files returning var_export()ed data, so that cached
 * structures are loaded from OPcache instead of being unserialised.
 */
final class PhpFile
{
    /**
     * @param int $mode the file's permissions (0640 for secrets)
     */
    public static function write(string $file, mixed $data, int $mode = 0o664): void
    {
        self::writeRaw($file, '<?php return ' . var_export($data, true) . ";\n", $mode);
    }

    public static function writeRaw(string $file, string $code, int $mode = 0o664): void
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
        if (!rename($temp, $file)) {
            @unlink($temp);
            throw new RuntimeException("Cannot move cache file into place: {$file}");
        }
        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($file, true);
        }
    }
}
