<?php

declare(strict_types=1);

namespace Inferno\Discovery;

use Inferno\Support\HttpsPost;
use Override;

/**
 * Posts submissions over HTTPS with certificate verification and without
 * following redirects.
 */
final readonly class HttpIndexNowTransport implements IndexNowTransport
{
    private const int TIMEOUT = 15;

    #[Override]
    public function post(string $url, string $json): int
    {
        return new HttpsPost(self::TIMEOUT)->send($url, ['Content-Type' => 'application/json; charset=utf-8'], $json);
    }
}
