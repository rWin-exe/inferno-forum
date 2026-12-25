<?php

declare(strict_types=1);

/*
 * Answers for CurlOidcHttpTest, run with PHP's built-in server:
 * php -S 127.0.0.1:PORT tests/Support/oidc-server.php
 */

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
switch ($path) {
    case '/.well-known/openid-configuration':
        header('Content-Type: application/json');
        echo json_encode(['issuer' => 'http://127.0.0.1:' . $_SERVER['SERVER_PORT'], 'accept' => $_SERVER['HTTP_ACCEPT'] ?? '', 'agent' => $_SERVER['HTTP_USER_AGENT'] ?? '']);
        break;
    case '/redirect':
        header('Location: /.well-known/openid-configuration', true, 302);
        break;
    case '/huge':
        header('Content-Type: application/json');
        echo str_repeat('x', 1024 * 1024 + 1);
        break;
    case '/echo':
        header('Content-Type: application/json');
        echo json_encode([
            'method' => $_SERVER['REQUEST_METHOD'] ?? '',
            'type' => $_SERVER['CONTENT_TYPE'] ?? '',
            'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
            'accept' => $_SERVER['HTTP_ACCEPT'] ?? '',
            'agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
            'body' => file_get_contents('php://input'),
        ]);
        break;
    default:
        http_response_code(404);
}
