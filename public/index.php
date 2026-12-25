<?php

declare(strict_types=1);

/*
 * Inferno Forum front controller. Every dynamic request enters here.
 */

if (PHP_SAPI === 'cli-server') {
    // Development server: let it serve existing static files directly.
    $path = parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH) ?: '/';
    $file = __DIR__ . $path;
    if ($path !== '/' && is_file($file) && !str_ends_with($file, '.php')) {
        return false;
    }
}

require dirname(__DIR__) . '/src/needs.php';
require dirname(__DIR__) . '/src/autoload.php';

try {
    $app = new Inferno\Kernel\Application(dirname(__DIR__));
} catch (Inferno\Kernel\ConfigurationException $e) {
    // The reason goes to the server's log only: visitors learn nothing about the settings.
    error_log('Inferno Forum cannot start: ' . $e->getMessage());
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    header('Retry-After: 60');
    echo "This board cannot start: its settings are incomplete. The server's log says what is wrong.\n";
    return;
}
$app->container->get(Inferno\Kernel\ErrorHandler::class)->register();
$request = Inferno\Http\Request::fromGlobals();
$response = $app->handle($request);
$response->send();
$app->terminate();
