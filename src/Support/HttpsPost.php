<?php

declare(strict_types=1);

namespace Inferno\Support;

use RuntimeException;

/**
 * Posts to a service over HTTPS with certificate verification, with cURL
 * where it is available and PHP's own HTTP streams otherwise. Redirects are
 * not followed: an address is used exactly as it was given.
 */
final readonly class HttpsPost
{
    public function __construct(private int $timeout = 10)
    {
    }

    /**
     * @param array<string, string> $headers
     * @return int the HTTP status of the answer
     * @throws RuntimeException when the service cannot be reached at all
     */
    public function send(string $url, array $headers, string $body): int
    {
        $lines = [];
        foreach ($headers + ['Content-Length' => (string) strlen($body)] as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        return function_exists('curl_init') ? $this->withCurl($url, $lines, $body) : $this->withStreams($url, $lines, $body);
    }

    /**
     * @param list<string> $headers
     */
    private function withCurl(string $url, array $headers, string $body): int
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_USERAGENT => 'InfernoForum',
        ] + CurlTrust::options());
        if (curl_exec($handle) === false) {
            throw new RuntimeException(curl_error($handle));
        }
        return (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    }

    /**
     * @param list<string> $headers
     */
    private function withStreams(string $url, array $headers, string $body): int
    {
        if (!str_starts_with(strtolower($url), 'https://')) {
            // What CURLOPT_PROTOCOLS ensures for cURL.
            throw new RuntimeException('Only HTTPS addresses are used.');
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", [...$headers, 'User-Agent: InfernoForum', 'Connection: close']),
                'content' => $body,
                'timeout' => $this->timeout,
                'follow_location' => 0,
                'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            throw new RuntimeException(error_get_last()['message'] ?? 'Connection failed.');
        }
        $meta = stream_get_meta_data($stream);
        fclose($stream);
        $status = 0;
        foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
            if (is_string($line) && preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        return $status;
    }
}
