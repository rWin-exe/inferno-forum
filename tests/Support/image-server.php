<?php

declare(strict_types=1);

/*
 * Images, pages, oEmbed answers and misbehaving answers for CurlImageFetcherTest,
 * CurlPageFetcherTest and CurlOembedLookupTest, run with PHP's built-in server:
 * php -S 127.0.0.1:PORT tests/Support/image-server.php
 */

$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$png = static function (int $width = 4, int $height = 3): string {
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 80, 20));
    ob_start();
    imagepng($image);
    return (string) ob_get_clean();
};
$chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

switch ($path) {
    case '/cat.png':
        header('Content-Type: image/png');
        header('X-Host-Seen: ' . ($_SERVER['HTTP_HOST'] ?? ''));
        echo $png();
        break;
    case '/claims-jpeg':
        // The type comes from the bytes, not from the header.
        header('Content-Type: image/jpeg');
        echo $png();
        break;
    case '/redirect':
        header('Location: /cat.png', true, 302);
        break;
    case '/redirect-absolute':
        header('Location: http://127.0.0.1:' . $_SERVER['SERVER_PORT'] . '/cat.png', true, 301);
        break;
    case '/loop':
        header('Location: /loop?' . random_int(0, PHP_INT_MAX), true, 302);
        break;
    case '/to-private':
        header('Location: http://10.0.0.1/x.png', true, 302);
        break;
    case '/to-file':
        header('Location: file:///etc/passwd', true, 302);
        break;
    case '/page':
        header('Content-Type: text/html');
        echo '<!doctype html><title>Not an image</title>';
        break;
    case '/article':
        header('Content-Type: text/html; charset=ISO-8859-1');
        echo "<!doctype html><title>Gr\xFC\xDFe</title><p>" . ($_SERVER['HTTP_USER_AGENT'] ?? '');
        break;
    case '/to-article':
        header('Location: /article?from=redirect', true, 302);
        break;
    case '/long-page':
        // Longer than what is read of a page, and says so.
        header('Content-Type: text/html');
        header('Content-Length: ' . (3 * 1024 * 1024));
        echo '<title>Long</title>' . str_repeat('x', 3 * 1024 * 1024 - 19);
        break;
    case '/drawing.svg':
        header('Content-Type: image/svg+xml');
        echo '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        break;
    case '/large':
        header('Content-Type: image/png');
        header('Content-Length: ' . (11 * 1024 * 1024));
        echo "\x89PNG\r\n\x1A\n";
        break;
    case '/large-unannounced':
        header('Content-Type: image/png');
        echo "\x89PNG\r\n\x1A\n";
        for ($i = 0; $i < 11; $i++) {
            echo str_repeat("\0", 1024 * 1024);
            flush();
        }
        break;
    case '/enormous.png':
        // A valid header for 30000 × 30000 pixels: a few bytes that would make a browser decode 3.6 GB.
        header('Content-Type: image/png');
        echo "\x89PNG\r\n\x1A\n" . $chunk('IHDR', pack('NNCCCCC', 30000, 30000, 8, 2, 0, 0, 0)) . $chunk('IEND', '');
        break;
    case '/oembed':
        // Like a video site's oEmbed endpoint; the frame's address names the question it answers.
        header('Content-Type: application/json');
        echo json_encode(['type' => 'video', 'thumbnail_url' => 'https://i.vimeocdn.com/video/1.jpg?' . http_build_query([
            'asked' => $_SERVER['QUERY_STRING'] ?? '',
            'accept' => $_SERVER['HTTP_ACCEPT'] ?? '',
        ])]);
        break;
    case '/oembed-without-frame':
        header('Content-Type: application/json');
        echo json_encode(['type' => 'video', 'title' => 'No frame']);
        break;
    case '/oembed-odd-frame':
        header('Content-Type: application/json');
        echo json_encode(['type' => 'video', 'thumbnail_url' => ['https://i.vimeocdn.com/video/1.jpg']]);
        break;
    case '/oembed-broken':
        header('Content-Type: application/json');
        echo '{"thumbnail_url": ';
        break;
    case '/oembed-large':
        header('Content-Type: application/json');
        echo json_encode(['thumbnail_url' => 'https://i.vimeocdn.com/video/1.jpg', 'html' => str_repeat('x', 70_000)]);
        break;
    default:
        http_response_code(404);
}
