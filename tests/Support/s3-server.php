<?php

declare(strict_types=1);

/*
 * A small stand-in for S3, for S3ClientTest (run with php -S). It keeps
 * objects in the directory named by INFERNO_FAKE_S3_DIR, logs every request
 * to log.jsonl there, and checks what the client must send: a Signature
 * Version 4 Authorization header for the test key, a date, the body's
 * SHA-256, and no "Expect: 100-continue".
 *
 * Keys under flaky/ fail once with 503, under broken/ always with 500,
 * under moved/ answer with a redirect, and under denied/ with 403.
 */

$dir = (string) getenv('INFERNO_FAKE_S3_DIR');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$headers = array_change_key_case(function_exists('getallheaders') ? getallheaders() : [], CASE_LOWER);
$body = (string) file_get_contents('php://input');

file_put_contents($dir . '/log.jsonl', json_encode([
    'method' => $method,
    'path' => $path,
    'range' => $headers['range'] ?? null,
    'type' => $headers['content-type'] ?? null,
    'expect' => $headers['expect'] ?? null,
    'host' => $headers['host'] ?? null,
    'length' => strlen($body),
]) . "\n", FILE_APPEND | LOCK_EX);

function fail(int $status, string $code, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n<Error><Code>{$code}</Code><Message>{$message}</Message></Error>";
    exit;
}

$authorization = $headers['authorization'] ?? '';
if (preg_match('~^AWS4-HMAC-SHA256 Credential=test-key/\d{8}/test-region/s3/aws4_request, ?SignedHeaders=([a-z0-9;-]+), ?Signature=[0-9a-f]{64}$~', $authorization, $m) !== 1
    || !in_array('host', explode(';', $m[1]), true) || !str_contains($m[1], 'x-amz-content-sha256;x-amz-date')
    || preg_match('/^\d{8}T\d{6}Z$/', $headers['x-amz-date'] ?? '') !== 1) {
    fail(403, 'AccessDenied', 'The request was not signed for the test key.');
}
if (isset($headers['expect'])) {
    fail(400, 'BadRequest', 'Expect is not used.');
}
// The bucket is in the path, or (virtual-hosted style) in the host name.
if (str_starts_with((string) ($headers['host'] ?? ''), 'test-bucket.')) {
    $path = '/test-bucket' . $path;
}
if (!str_starts_with($path, '/test-bucket/')) {
    fail(404, 'NoSuchBucket', 'The specified bucket does not exist');
}
$key = substr($path, strlen('/test-bucket/'));
$counter = $dir . '/count-' . sha1($key);
$attempts = (int) @file_get_contents($counter) + 1;
file_put_contents($counter, (string) $attempts);

if (str_starts_with($key, 'flaky/') && $attempts === 1) {
    fail(503, 'SlowDown', 'Please reduce your request rate.');
}
if (str_starts_with($key, 'broken/')) {
    fail(500, 'InternalError', 'We encountered an internal error. Please try again.');
}
if (str_starts_with($key, 'moved/')) {
    http_response_code(301);
    header('Location: http://example.invalid/elsewhere');
    exit;
}
if (str_starts_with($key, 'denied/')) {
    fail(403, 'AccessDenied', 'Access Denied');
}

$file = $dir . '/objects/' . sha1($key);
switch ($method) {
    case 'PUT':
        if (hash('sha256', $body) !== ($headers['x-amz-content-sha256'] ?? '')) {
            fail(400, 'XAmzContentSHA256Mismatch', 'The provided x-amz-content-sha256 header does not match what was computed.');
        }
        @mkdir($dir . '/objects');
        file_put_contents($file, $body);
        file_put_contents($file . '.type', $headers['content-type'] ?? 'binary/octet-stream');
        http_response_code(200);
        exit;
    case 'GET':
    case 'HEAD':
        if (!is_file($file)) {
            fail(404, 'NoSuchKey', 'The specified key does not exist.');
        }
        $data = (string) file_get_contents($file);
        header('Content-Type: ' . file_get_contents($file . '.type'));
        if (preg_match('/^bytes=(\d+)-(\d*)$/', $headers['range'] ?? '', $r) === 1) {
            $first = (int) $r[1];
            $last = $r[2] === '' ? strlen($data) - 1 : min((int) $r[2], strlen($data) - 1);
            if ($first >= strlen($data)) {
                header('Content-Range: bytes */' . strlen($data));
                fail(416, 'InvalidRange', 'The requested range is not satisfiable');
            }
            http_response_code(206);
            header('Content-Range: bytes ' . $first . '-' . $last . '/' . strlen($data));
            $data = substr($data, $first, $last - $first + 1);
        }
        header('Content-Length: ' . strlen($data));
        if ($method === 'GET') {
            echo $data;
        }
        exit;
    case 'DELETE':
        @unlink($file);
        @unlink($file . '.type');
        http_response_code(204);
        exit;
    default:
        fail(405, 'MethodNotAllowed', 'The specified method is not allowed against this resource.');
}
