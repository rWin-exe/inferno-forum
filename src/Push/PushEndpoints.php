<?php

declare(strict_types=1);

namespace Inferno\Push;

use Inferno\Kernel\Attribute\FromConfig;
use Uri\Rfc3986\Uri;

/**
 * Which push endpoints the board sends to. Browsers hand over an endpoint
 * URL when they subscribe, and the server later posts to it, so only HTTPS
 * URLs on the configured push service hosts are accepted: a subscription can
 * never make the server request an internal address.
 */
final readonly class PushEndpoints
{
    public const int MAX_LENGTH = 2000;

    /**
     * @param list<string> $hosts exact host names, or "*.example.com" for its subdomains
     */
    public function __construct(
        #[FromConfig('push.hosts')] private array $hosts = ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com', '*.push.apple.com', '*.notify.windows.com'],
    ) {
    }

    public function allows(string $endpoint): bool
    {
        if (strlen($endpoint) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f]/', $endpoint) === 1) {
            return false;
        }
        $uri = Uri::parse($endpoint);
        if ($uri === null || $uri->getScheme() !== 'https' || $uri->getUserInfo() !== null || ($uri->getPort() !== null && $uri->getPort() !== 443)) {
            return false;
        }
        $host = strtolower((string) $uri->getHost());
        foreach ($this->hosts as $allowed) {
            $allowed = strtolower($allowed);
            if (str_starts_with($allowed, '*.') ? str_ends_with($host, substr($allowed, 1)) && strlen($host) > strlen($allowed) - 1 : $host === $allowed) {
                return true;
            }
        }
        return false;
    }

    /** The origin a VAPID token is issued for ("aud", RFC 8292). */
    public static function audience(string $endpoint): string
    {
        $uri = Uri::parse($endpoint) ?? throw new \InvalidArgumentException('Invalid endpoint.');
        $port = $uri->getPort();
        return 'https://' . strtolower((string) $uri->getHost()) . ($port !== null && $port !== 443 ? ':' . $port : '');
    }
}
