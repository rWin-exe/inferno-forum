<?php

declare(strict_types=1);

namespace Inferno\Push;

use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Support\HttpsPost;
use Override;
use RuntimeException;

/**
 * Posts to push services over HTTPS with certificate verification. Redirects
 * are not followed: an endpoint is used exactly as it was checked.
 */
final readonly class HttpPushTransport implements PushTransport
{
    public function __construct(
        #[FromConfig('push.timeout')] private int $timeout = 10,
    ) {
    }

    #[Override]
    public function post(string $url, array $headers, string $body): int
    {
        try {
            return new HttpsPost($this->timeout)->send($url, $headers, $body);
        } catch (RuntimeException $e) {
            throw new RuntimeException('Push service unreachable: ' . $e->getMessage(), 0, $e);
        }
    }
}
