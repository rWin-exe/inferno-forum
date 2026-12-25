<?php

declare(strict_types=1);

namespace Inferno\Media;

use Inferno\Webhook\AddressPolicy;
use Inferno\Webhook\HostResolver;
use Uri\WhatWg\Url;

/**
 * GET requests to other sites on behalf of readers (images, what a video
 * site says about a video, and pages that members link to), guarded against being turned against the
 * board's own network: every address a host name resolves to must be
 * public, the connection goes to the address that was checked (so the name
 * cannot be pointed elsewhere in between), and each redirect is checked like
 * the first address. A proxy configured in the environment is never used,
 * since it would look the name up itself.
 *
 * Limits: the caller's size limit, 5 seconds to connect, 10 seconds without
 * data, 20 seconds in all including redirects (pages: as the caller says),
 * three redirects.
 */
final readonly class GuardedHttp
{
    private const int MAX_REDIRECTS = 3;
    private const float TOTAL_SECONDS = 20.0;
    private const int CONNECT_SECONDS = 5;
    private const int SILENCE_SECONDS = 10;
    /** Names that only mean something inside a network. */
    private const string LOCAL_NAMES = '/(?:^|\.)(?:localhost|local|internal|intranet|home|lan|corp|localdomain|home\.arpa)$/i';

    /**
     * @param list<string> $trustedAddresses
     */
    public function __construct(
        private HostResolver $resolver,
        private bool $allowPrivate = false,
        /** Tests only: any port, a certificate authority and addresses of their own. */
        private bool $anyPort = false,
        private ?string $caFile = null,
        private array $trustedAddresses = [],
    ) {
    }

    /**
     * The body of the site's answer, after up to three redirects.
     *
     * @param non-empty-string $accept
     * @param non-empty-string $userAgent
     * @throws ImageProxyException when the address may not be fetched, the site
     *         does not answer with 200, or the answer is larger than $maxBytes
     */
    public function get(string $url, string $accept, int $maxBytes, string $userAgent): string
    {
        return $this->load($url, $accept, null, $maxBytes, $userAgent, self::TOTAL_SECONDS)['body'];
    }

    /**
     * The first $maxBytes of the site's answer, after up to three redirects,
     * with the address it came from in the end and its type. An answer of
     * another type than wanted is not read.
     *
     * @param non-empty-string $accept
     * @param non-empty-string $types a pattern for the Content-Type header
     * @param non-empty-string $userAgent
     * @return array{url: string, type: string, body: string}
     * @throws ImageProxyException when the address may not be fetched, the site
     *         does not answer with 200, or sends something else (status 415)
     */
    public function beginning(string $url, string $accept, string $types, int $maxBytes, string $userAgent, float $seconds): array
    {
        return $this->load($url, $accept, $types, $maxBytes, $userAgent, $seconds);
    }

    /**
     * @param non-empty-string $accept
     * @param non-empty-string|null $types null to take any type, and to refuse what is larger than $maxBytes instead of cutting it
     * @param non-empty-string $userAgent
     * @return array{url: string, type: string, body: string}
     */
    private function load(string $url, string $accept, ?string $types, int $maxBytes, string $userAgent, float $seconds): array
    {
        if (!function_exists('curl_init')) {
            throw new ImageProxyException('Fetching from other sites needs PHP\'s cURL extension.', 503, failure: FetchFailure::NoCurl);
        }
        $deadline = microtime(true) + $seconds;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->target($url);
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new ImageProxyException('The site took too long.', 504, failure: FetchFailure::Slow);
            }
            [$status, $location, $body, $type] = $this->request($target, $remaining, $accept, $types, $maxBytes, $userAgent);
            if ($status >= 300 && $status < 400 && $location !== null) {
                $next = Url::parse($location, Url::parse($target['url']));
                if ($next === null) {
                    throw new ImageProxyException('The site redirected to an invalid address.', 404, failure: FetchFailure::Redirects);
                }
                $url = $next->toAsciiString();
                continue;
            }
            if ($status !== 200) {
                throw new ImageProxyException("The site answered {$status}.", 404, failure: FetchFailure::Status, answered: $status);
            }
            if ($types !== null && preg_match($types, $type) !== 1) {
                throw new ImageProxyException('The site sent something else.', 415, failure: FetchFailure::Type);
            }
            return ['url' => $target['url'], 'type' => $type, 'body' => $body];
        }
        throw new ImageProxyException('The site redirected too often.', 404, failure: FetchFailure::Redirects);
    }

    /**
     * Checks an address and resolves its host.
     *
     * @return array{url: string, host: string, port: int, ip: string}
     */
    private function target(string $raw): array
    {
        $url = Url::parse($raw);
        if ($url === null || !in_array($url->getScheme(), ['http', 'https'], true)
            || ($url->getUsername() ?? '') !== '' || ($url->getPassword() ?? '') !== '') {
            throw new ImageProxyException('This address cannot be fetched.', 403, failure: FetchFailure::Refused);
        }
        $port = $url->getPort();
        if ($port !== null && !$this->anyPort) {
            throw new ImageProxyException('Only the standard ports can be fetched.', 403, failure: FetchFailure::Port);
        }
        $host = trim((string) $url->getAsciiHost(), '[]');
        if ($host === '') {
            throw new ImageProxyException('This address cannot be fetched.', 403, failure: FetchFailure::Refused);
        }
        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (!$this->allowPrivate && !$literal && (!str_contains($host, '.') || preg_match(self::LOCAL_NAMES, $host) === 1)) {
            throw new ImageProxyException('This address cannot be fetched.', 403, failure: FetchFailure::Refused);
        }
        $addresses = $this->resolver->resolve($host);
        if ($addresses === []) {
            throw new ImageProxyException('The site\'s name does not resolve.', 404, failure: FetchFailure::UnknownName);
        }
        // Every address must be public, not just the first: the connection must not depend on luck.
        // Boards on an intranet may allow private networks, but never loopback or link-local addresses.
        if (!array_all($addresses, fn (string $ip): bool => AddressPolicy::isPublic($ip)
            || ($this->allowPrivate && AddressPolicy::isPrivateNetwork($ip))
            || in_array($ip, $this->trustedAddresses, true))) {
            throw new ImageProxyException('This address cannot be fetched.', 403, failure: FetchFailure::Refused);
        }
        return [
            'url' => $url->toAsciiString(),
            'host' => $host,
            'port' => $port ?? ($url->getScheme() === 'https' ? 443 : 80),
            'ip' => $addresses[0],
        ];
    }

    /**
     * @param array{url: string, host: string, port: int, ip: string} $target
     * @param non-empty-string $accept
     * @param non-empty-string|null $types
     * @param non-empty-string $userAgent
     * @return array{0: int, 1: ?string, 2: string, 3: string} status, Location, body, Content-Type
     */
    private function request(array $target, float $remaining, string $accept, ?string $types, int $maxBytes, string $userAgent): array
    {
        $body = '';
        $type = '';
        $tooLarge = false;
        $enough = false;
        $location = null;
        $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
        $handle = curl_init($target['url']);
        curl_setopt_array($handle, [
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$ip}"],
            // An empty proxy turns off proxies from the environment (http_proxy and the like).
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_SECONDS,
            CURLOPT_TIMEOUT_MS => max(1, (int) ($remaining * 1000)),
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => self::SILENCE_SECONDS,
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_HTTPHEADER => ['Accept: ' . $accept],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location, &$type, &$tooLarge, $types, $maxBytes): int {
                if (preg_match('/^Location:\s*(.+?)\s*$/i', $line, $m) === 1) {
                    $location = $m[1];
                } elseif (preg_match('/^Content-Type:\s*(.+?)\s*$/i', $line, $m) === 1) {
                    $type = $m[1];
                } elseif ($types === null && preg_match('/^Content-Length:\s*(\d+)\s*$/i', $line, $m) === 1 && (int) $m[1] > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                } elseif (preg_match('#^HTTP/\S+\s+\d#', $line) === 1) {
                    // A new response (after 100 Continue).
                    $location = null;
                    $type = '';
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$type, &$tooLarge, &$enough, $types, $maxBytes): int {
                if ($types !== null && (preg_match($types, $type) !== 1 || strlen($body) + strlen($chunk) >= $maxBytes)) {
                    // Not what was asked for, or as much of it as is needed: the rest is not read.
                    $body = substr($body . $chunk, 0, $maxBytes);
                    $enough = true;
                    return 0;
                }
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($this->caFile !== null && $this->caFile !== '') {
            curl_setopt($handle, CURLOPT_CAINFO, $this->caFile);
        }
        $ok = curl_exec($handle);
        if ($tooLarge) {
            throw new ImageProxyException(sprintf('The answer is larger than %s.', $maxBytes >= 1048576 ? intdiv($maxBytes, 1048576) . ' MB' : intdiv($maxBytes, 1024) . ' KB'), 413);
        }
        if ($ok === false && !$enough) {
            $timedOut = curl_errno($handle) === CURLE_OPERATION_TIMEDOUT;
            throw $timedOut
                ? new ImageProxyException('The site took too long.', 504, failure: FetchFailure::Slow)
                : new ImageProxyException('The site could not be reached.', 404, failure: FetchFailure::Unreachable);
        }
        return [(int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $location, $body, $type];
    }
}
