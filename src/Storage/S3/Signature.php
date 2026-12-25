<?php

declare(strict_types=1);

namespace Inferno\Storage\S3;

use SensitiveParameter;

/**
 * Signs requests to S3-compatible object storage with AWS Signature
 * Version 4, the scheme AWS S3, Cloudflare R2, Backblaze B2, MinIO, Garage,
 * Ceph and the other S3-compatible services understand.
 *
 * The signature covers the method, the path, the query, the host, the date
 * and the SHA-256 of the body, so a request cannot be replayed later than
 * a few minutes, sent to another bucket or given another body.
 */
final readonly class Signature
{
    public const string ALGORITHM = 'AWS4-HMAC-SHA256';
    /** SHA-256 of an empty body. */
    public const string EMPTY_BODY = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    public function __construct(
        public string $accessKey,
        #[SensitiveParameter] private string $secretKey,
        public string $region,
        #[SensitiveParameter] private string $sessionToken = '',
        private string $service = 's3',
    ) {
    }

    /**
     * The headers to send with a request: those given (which must include
     * host), x-amz-date, x-amz-content-sha256, the session token if there is
     * one, and authorization. Names come back in lower case.
     *
     * @param string $path the path as it goes on the wire, before encoding ("/bucket/2026/12/a.jpg")
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @param string $bodyHash hex SHA-256 of the body
     * @return array<string, string>
     */
    public function sign(string $method, string $path, array $query, array $headers, string $bodyHash, int $time): array
    {
        $date = gmdate('Ymd\THis\Z', $time);
        $headers = array_change_key_case($headers, CASE_LOWER);
        $headers['x-amz-date'] = $date;
        $headers['x-amz-content-sha256'] = $bodyHash;
        if ($this->sessionToken !== '') {
            $headers['x-amz-security-token'] = $this->sessionToken;
        }
        ksort($headers, SORT_STRING);

        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ':' . (string) preg_replace('/\s+/', ' ', trim($value)) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));
        $request = implode("\n", [strtoupper($method), self::encodePath($path), self::encodeQuery($query), $canonicalHeaders, $signedHeaders, $bodyHash]);

        $scope = substr($date, 0, 8) . "/{$this->region}/{$this->service}/aws4_request";
        $headers['authorization'] = self::ALGORITHM . " Credential={$this->accessKey}/{$scope}, SignedHeaders={$signedHeaders}, Signature=" . $this->signature($date, $scope, $request);
        return $headers;
    }

    /** Each part of the path percent-encoded once, as RFC 3986 asks (S3 does not encode twice). */
    public static function encodePath(string $path): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $path)));
    }

    /**
     * @param array<string, string> $query
     */
    public static function encodeQuery(array $query): string
    {
        $pairs = [];
        foreach ($query as $name => $value) {
            $pairs[rawurlencode((string) $name)] = rawurlencode($value);
        }
        ksort($pairs, SORT_STRING);
        $encoded = [];
        foreach ($pairs as $name => $value) {
            $encoded[] = $name . '=' . $value;
        }
        return implode('&', $encoded);
    }

    private function signature(string $date, string $scope, string $request): string
    {
        $key = hash_hmac('sha256', substr($date, 0, 8), 'AWS4' . $this->secretKey, true);
        foreach ([$this->region, $this->service, 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }
        return hash_hmac('sha256', self::ALGORITHM . "\n{$date}\n{$scope}\n" . hash('sha256', $request), $key);
    }
}
