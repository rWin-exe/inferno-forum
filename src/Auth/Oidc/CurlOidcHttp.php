<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

use Inferno\Kernel\Attribute\FromConfig;
use Inferno\Webhook\AddressPolicy;
use Inferno\Webhook\HostResolver;
use Override;
use Uri\WhatWg\Url;

/**
 * Talks to sign-in providers over HTTPS, guarded like the image proxy: the
 * address an administrator entered can only point at the public internet,
 * every address its name resolves to must be public, the connection goes to
 * the address that was checked, and redirects are not followed. A proxy
 * configured in the environment is never used, since it would look the name
 * up itself. Boards whose provider runs on their own network can allow
 * private networks (oidc.allow_private_addresses), over plain HTTP as well.
 *
 * Limits: 1 MB per answer, 5 seconds to connect, 10 seconds in all.
 */
final readonly class CurlOidcHttp implements OidcHttp
{
    public const int MAX_BYTES = 1024 * 1024;
    private const int CONNECT_SECONDS = 5;
    private const int TOTAL_SECONDS = 10;
    /** Names that only mean something inside a network. */
    private const string LOCAL_NAMES = '/(?:^|\.)(?:localhost|local|internal|intranet|home|lan|corp|localdomain|home\.arpa)$/i';

    /**
     * @param list<string> $trustedAddresses
     */
    public function __construct(
        private HostResolver $resolver,
        #[FromConfig('oidc.allow_private_addresses')] private bool $allowPrivate = false,
        /** Tests only: a certificate authority and addresses of their own, reached over plain HTTP too. */
        private ?string $caFile = null,
        private array $trustedAddresses = [],
    ) {
    }

    #[Override]
    public function get(string $url, array $headers = []): array
    {
        return $this->request($url, null, $headers);
    }

    #[Override]
    public function post(string $url, array $fields, array $headers = []): array
    {
        return $this->request($url, http_build_query($fields, '', '&', PHP_QUERY_RFC3986), ['Content-Type' => 'application/x-www-form-urlencoded'] + $headers);
    }

    #[Override]
    public function isUsableAddress(string $url): bool
    {
        $parsed = Url::parse($url);
        if ($parsed === null || ($parsed->getUsername() ?? '') !== '' || ($parsed->getPassword() ?? '') !== '' || (string) $parsed->getAsciiHost() === '') {
            return false;
        }
        $host = trim((string) $parsed->getAsciiHost(), '[]');
        return $parsed->getScheme() === 'https'
            || ($parsed->getScheme() === 'http' && ($this->allowPrivate || in_array($host, $this->trustedAddresses, true)));
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private function request(string $url, ?string $body, array $headers): array
    {
        if (!function_exists('curl_init')) {
            throw new OidcException('Signing in with a provider needs PHP\'s cURL extension.');
        }
        $target = $this->target($url);
        $received = '';
        $tooLarge = false;
        $lines = [];
        foreach ($headers + ['Accept' => 'application/json', 'User-Agent' => 'InfernoForum-SignIn'] as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
        $handle = curl_init($target['url']);
        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$ip}"],
            // An empty proxy turns off proxies from the environment (http_proxy and the like).
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_SECONDS,
            CURLOPT_TIMEOUT => self::TOTAL_SECONDS,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$tooLarge): int {
                if (preg_match('/^Content-Length:\s*(\d+)\s*$/i', $line, $m) === 1 && (int) $m[1] > self::MAX_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received, &$tooLarge): int {
                if (strlen($received) + strlen($chunk) > self::MAX_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $received .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt_array($handle, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body]);
        } else {
            curl_setopt($handle, CURLOPT_HTTPGET, true);
        }
        if ($this->caFile !== null && $this->caFile !== '') {
            curl_setopt($handle, CURLOPT_CAINFO, $this->caFile);
        }
        $ok = curl_exec($handle);
        if ($tooLarge) {
            throw new OidcException("The answer from {$target['host']} is larger than 1 MB.");
        }
        if ($ok === false) {
            throw new OidcException("{$target['host']} could not be reached: " . curl_error($handle));
        }
        return ['status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $received];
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
            throw new OidcException("The address {$raw} cannot be used.");
        }
        $host = trim((string) $url->getAsciiHost(), '[]');
        if ($host === '') {
            throw new OidcException("The address {$raw} cannot be used.");
        }
        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (!$this->allowPrivate && !$literal && (!str_contains($host, '.') || preg_match(self::LOCAL_NAMES, $host) === 1)) {
            throw new OidcException("{$host} is not a name on the public internet.");
        }
        $addresses = $this->resolver->resolve($host);
        if ($addresses === []) {
            throw new OidcException("The name {$host} does not resolve.");
        }
        $trusted = fn (string $ip): bool => in_array($ip, $this->trustedAddresses, true);
        $inside = fn (string $ip): bool => $trusted($ip) || ($this->allowPrivate && AddressPolicy::isPrivateNetwork($ip));
        // Every address must be acceptable, not just the first: the connection must not depend on luck.
        if (!array_all($addresses, static fn (string $ip): bool => AddressPolicy::isPublic($ip) || $inside($ip))) {
            throw new OidcException("{$host} is not on the public internet.");
        }
        if ($url->getScheme() === 'http' && !array_all($addresses, $inside)) {
            throw new OidcException('Providers on the internet are reached over HTTPS only.');
        }
        $port = $url->getPort();
        return [
            'url' => $url->toAsciiString(),
            'host' => $host,
            'port' => $port ?? ($url->getScheme() === 'https' ? 443 : 80),
            'ip' => $addresses[0],
        ];
    }
}
