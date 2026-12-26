<?php

declare(strict_types=1);

namespace Inferno\Webhook;

use Inferno\Support\CurlTrust;
use Override;
use RuntimeException;

/**
 * cURL with the checked address pinned (CURLOPT_RESOLVE), HTTPS only,
 * certificate verification and no redirects.
 */
final readonly class CurlWebhookTransport implements WebhookTransport
{
    private const int TIMEOUT = 10;

    #[Override]
    public function post(string $url, array $target, array $headers, string $body): int
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Webhooks need PHP\'s cURL extension.');
        }
        $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$ip}"],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_USERAGENT => 'InfernoForum-Webhooks',
        ] + CurlTrust::options());
        if (curl_exec($handle) === false) {
            throw new RuntimeException('Receiver unreachable: ' . curl_error($handle));
        }
        return (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    }
}
