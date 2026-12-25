<?php

declare(strict_types=1);

namespace Inferno\Media;

use Inferno\Http\Request;
use Inferno\Http\Response;

/** The answers of the board's image proxy: the image, not modified, or why there is none. */
final class ImageResponse
{
    /**
     * @param array{type: string, size: int, etag: string, file: string, fetched_at: int} $image
     */
    public static function of(array $image, Request $request): ?Response
    {
        $headers = [
            'Content-Type' => $image['type'],
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'public, max-age=86400',
            'ETag' => $image['etag'],
            'Last-Modified' => gmdate('D, d M Y H:i:s', $image['fetched_at']) . ' GMT',
            // Even opened on its own, the response is an image and nothing else.
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
        if ($image['etag'] !== '' && $request->header('If-None-Match') === $image['etag']) {
            return new Response('', 304, $headers);
        }
        $body = @file_get_contents($image['file']);
        if ($body === false) {
            return null;
        }
        return new Response($body, 200, [...$headers, 'Content-Length' => (string) strlen($body)]);
    }

    public static function failure(ImageProxyException $e): Response
    {
        $headers = ['Cache-Control' => in_array($e->status, [429, 503], true) ? 'no-store' : 'public, max-age=600'];
        if ($e->retryAfter > 0) {
            $headers['Retry-After'] = (string) $e->retryAfter;
        }
        return new Response('', $e->status, $headers);
    }
}
