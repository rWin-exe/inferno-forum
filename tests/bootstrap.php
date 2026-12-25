<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';

// The classes of the tests themselves: Inferno\Tests\Support\TestClient is in tests/Support/TestClient.php.
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Inferno\\Tests\\')) {
        $file = __DIR__ . '/' . strtr(substr($class, 14), '\\', '/') . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

error_reporting(E_ALL);
date_default_timezone_set('UTC');
