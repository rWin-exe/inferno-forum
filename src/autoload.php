<?php

declare(strict_types=1);

/*
 * Finds the board's classes: Inferno\Forum\Thread is in src/Forum/Thread.php.
 *
 * The board has no packages, so this is all the autoloading it needs. There is
 * nothing to generate and nothing to install: the files of a download or a
 * clone run as they are, also where only an FTP client gets to the server.
 */

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Inferno\\')) {
        $file = __DIR__ . '/' . strtr(substr($class, 8), '\\', '/') . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

require_once __DIR__ . '/View/helpers.php';
