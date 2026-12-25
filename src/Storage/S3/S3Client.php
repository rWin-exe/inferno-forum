<?php

declare(strict_types=1);

namespace Inferno\Storage\S3;

use Closure;
use Inferno\Storage\Keys;
use Inferno\Storage\StorageException;
use Inferno\Support\Value;
use SensitiveParameter;

/**
 * A small client for S3-compatible object storage: put, get (whole or a
 * byte range), head and delete single objects, signed with Signature
 * Version 4. Bodies are streamed from and to files, so large files never
 * have to fit in memory, and every upload is signed with the SHA-256 of
 * its content, so the bucket refuses one that arrives damaged.
 *
 * Connection failures, time-outs and the 500, 502, 503 and 504 answers
 * S3 gives when it is busy are tried twice more, after 0.25 and 1 second.
 * Certificates are always checked; a private certificate authority can be
 * named with ca_file.
 */
final class S3Client
{
    private const int CONNECT_SECONDS = 5;
    private const int RETRIES = 2;
    /** How much of an error answer is kept for the message. */
    private const int ERROR_BYTES = 65_536;
    /** Bodies kept in memory up to this size, then in a temporary file. */
    private const int MEMORY_BYTES = 2 * 1024 * 1024;
    private const array RETRY_STATUSES = [500, 502, 503, 504];
    /** Connection refused, host not found, time-out, send/receive errors, an empty answer, a failed TLS handshake. */
    private const array RETRY_ERRORS = [6, 7, 28, 35, 52, 55, 56];

    private readonly string $scheme;
    private readonly string $host;
    private readonly string $basePath;

    /**
     * @param string $endpoint the service's address: https://s3.eu-central-1.amazonaws.com, https://<account>.r2.cloudflarestorage.com, http://10.0.0.7:9000
     * @param bool $pathStyle true: https://host/bucket/key (every service); false: https://bucket.host/key (AWS, R2, B2, Spaces, …)
     * @param Closure(): int|null $clock tests only
     */
    public function __construct(
        string $endpoint,
        public readonly string $bucket,
        private readonly Signature $signature,
        private readonly bool $pathStyle = true,
        private readonly int $timeout = 60,
        private readonly string $caFile = '',
        private readonly ?Closure $clock = null,
    ) {
        $parts = parse_url($endpoint);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new StorageException('The S3 endpoint must be an http:// or https:// address without user name, query or fragment.');
        }
        if (preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket) !== 1) {
            throw new StorageException('The S3 bucket name must be 3 to 63 lower-case letters, digits, dots and dashes.');
        }
        $this->scheme = $parts['scheme'];
        $host = str_contains($parts['host'], ':') && !str_starts_with($parts['host'], '[') ? '[' . $parts['host'] . ']' : $parts['host'];
        $default = $this->scheme === 'https' ? 443 : 80;
        $this->host = strtolower($host) . (isset($parts['port']) && $parts['port'] !== $default ? ':' . $parts['port'] : '');
        $this->basePath = rtrim($parts['path'] ?? '', '/');
    }

    /**
     * @param array<string, mixed> $config the "s3" part of config/storage.php
     * @throws StorageException when a setting is missing or malformed
     */
    public static function fromConfig(#[SensitiveParameter] array $config): self
    {
        foreach (['endpoint', 'bucket', 'key', 'secret'] as $setting) {
            if (!is_string($config[$setting] ?? null) || $config[$setting] === '') {
                throw new StorageException("storage.s3.{$setting} is not set.");
            }
        }
        return new self(
            endpoint: (string) $config['endpoint'],
            bucket: (string) $config['bucket'],
            signature: new Signature(
                (string) $config['key'],
                (string) $config['secret'],
                is_string($config['region'] ?? null) && $config['region'] !== '' ? $config['region'] : 'us-east-1',
                is_string($config['session_token'] ?? null) ? $config['session_token'] : '',
            ),
            pathStyle: (bool) ($config['path_style'] ?? true),
            timeout: max(1, Value::int($config['timeout'] ?? null, 60)),
            caFile: is_string($config['ca_file'] ?? null) ? $config['ca_file'] : '',
        );
    }

    /** The bucket's address, for messages (no credentials). */
    public function address(): string
    {
        return $this->pathStyle
            ? "{$this->scheme}://{$this->host}{$this->basePath}/{$this->bucket}"
            : "{$this->scheme}://{$this->bucket}.{$this->host}{$this->basePath}";
    }

    /** @throws StorageException */
    public function putFile(string $key, string $path, string $contentType): void
    {
        $size = @filesize($path);
        $hash = @hash_file('sha256', $path);
        if ($size === false || $hash === false) {
            throw new StorageException("The file {$path} could not be read.");
        }
        $this->expect($this->send('PUT', $key, ['content-type' => $contentType], bodyHash: $hash, bodyFile: $path, bodySize: $size), [200], $key);
    }

    /** @throws StorageException */
    public function putContents(string $key, string $contents, string $contentType): void
    {
        $this->expect($this->send('PUT', $key, ['content-type' => $contentType], bodyHash: hash('sha256', $contents), body: $contents), [200], $key);
    }

    /**
     * The object, or the bytes $first to $last of it (both included; $last
     * null for the rest), in a temporary stream positioned at its start.
     *
     * @return resource|null null when there is no such object
     * @throws StorageException
     */
    public function getStream(string $key, int $first = 0, ?int $last = null): mixed
    {
        $range = $first > 0 || $last !== null ? ['range' => 'bytes=' . $first . '-' . ($last ?? '')] : [];
        $sink = fopen('php://temp/maxmemory:' . self::MEMORY_BYTES, 'w+b');
        if ($sink === false) {
            throw new StorageException('No temporary stream could be opened.');
        }
        try {
            $response = $this->send('GET', $key, $range, sink: $sink);
        } catch (StorageException $e) {
            fclose($sink);
            throw $e;
        }
        if ($response['status'] !== 200 && $response['status'] !== 206) {
            fclose($sink);
            if ($response['status'] === 404 || $response['status'] === 416) {
                return null;
            }
            $this->expect($response, [200, 206], $key);
        }
        rewind($sink);
        return $sink;
    }

    /**
     * @return bool false when there is no such object
     * @throws StorageException
     */
    public function getToFile(string $key, string $target): bool
    {
        $sink = @fopen($target, 'w+b');
        if ($sink === false) {
            throw new StorageException("The file {$target} could not be written.");
        }
        $complete = false;
        try {
            $response = $this->send('GET', $key, [], sink: $sink);
            if ($response['status'] === 404) {
                return false;
            }
            $this->expect($response, [200], $key);
            $complete = true;
            return true;
        } finally {
            fclose($sink);
            if (!$complete) {
                @unlink($target);
            }
        }
    }

    /**
     * @return array{size: int, type: string}|null null when there is no such object
     * @throws StorageException
     */
    public function head(string $key): ?array
    {
        $response = $this->send('HEAD', $key);
        if ($response['status'] === 404) {
            return null;
        }
        $this->expect($response, [200], $key);
        return ['size' => (int) ($response['headers']['content-length'] ?? 0), 'type' => $response['headers']['content-type'] ?? ''];
    }

    /** Removes the object; S3 answers the same whether it was there or not. @throws StorageException */
    public function delete(string $key): void
    {
        $this->expect($this->send('DELETE', $key), [200, 204, 404], $key);
    }

    /**
     * @param 'GET'|'HEAD'|'PUT'|'DELETE' $method
     * @param array<string, string> $headers
     * @param resource|null $sink where a successful answer's body goes
     * @return array{status: int, headers: array<string, string>, body: string}
     * @throws StorageException when the bucket cannot be reached
     */
    private function send(
        string $method,
        string $key,
        array $headers = [],
        string $bodyHash = Signature::EMPTY_BODY,
        ?string $body = null,
        ?string $bodyFile = null,
        int $bodySize = 0,
        mixed $sink = null,
    ): array {
        if (!function_exists('curl_init')) {
            throw new StorageException('S3 storage needs PHP\'s cURL extension.');
        }
        Keys::check($key);
        [$host, $path] = $this->pathStyle
            ? [$this->host, "{$this->basePath}/{$this->bucket}/{$key}"]
            : ["{$this->bucket}.{$this->host}", "{$this->basePath}/{$key}"];
        $url = "{$this->scheme}://{$host}" . Signature::encodePath($path);

        for ($attempt = 0; ; $attempt++) {
            $signed = $this->signature->sign($method, $path, [], ['host' => $host] + $headers, $bodyHash, $this->now());
            $lines = ['Expect:'];
            foreach ($signed as $name => $value) {
                $lines[] = $name . ': ' . $value;
            }
            $status = 0;
            $received = [];
            $error = '';
            $file = null;
            if (is_resource($sink)) {
                ftruncate($sink, 0);
                rewind($sink);
            }

            $curl = curl_init($url);
            $options = [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => self::CONNECT_SECONDS,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_NOBODY => $method === 'HEAD',
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$status, &$received): int {
                    if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m) === 1) {
                        // A new status line (after "100 Continue") starts the headers over.
                        $status = (int) $m[1];
                        $received = [];
                    } elseif (str_contains($line, ':')) {
                        [$name, $value] = explode(':', $line, 2);
                        $received[strtolower(trim($name))] = trim($value);
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$status, &$error, $sink): int {
                    if ($status >= 200 && $status < 300 && is_resource($sink)) {
                        return (int) fwrite($sink, $chunk);
                    }
                    if (strlen($error) < self::ERROR_BYTES) {
                        $error .= substr($chunk, 0, self::ERROR_BYTES - strlen($error));
                    }
                    return strlen($chunk);
                },
            ];
            if ($this->caFile !== '') {
                $options[CURLOPT_CAINFO] = $this->caFile;
            }
            if ($bodyFile !== null) {
                $file = @fopen($bodyFile, 'rb');
                if ($file === false) {
                    throw new StorageException("The file {$bodyFile} could not be read.");
                }
                $options[CURLOPT_UPLOAD] = true;
                $options[CURLOPT_INFILE] = $file;
                $options[CURLOPT_INFILESIZE] = $bodySize;
            } elseif ($body !== null) {
                $options[CURLOPT_POSTFIELDS] = $body;
            }
            curl_setopt_array($curl, $options);
            $ok = curl_exec($curl);
            $errno = curl_errno($curl);
            $message = curl_error($curl);
            if (is_resource($file)) {
                fclose($file);
            }

            $retry = $ok === false ? in_array($errno, self::RETRY_ERRORS, true) : in_array($status, self::RETRY_STATUSES, true);
            if ($retry && $attempt < self::RETRIES) {
                usleep(250_000 * 4 ** $attempt);
                continue;
            }
            if ($ok === false) {
                throw new StorageException("The S3 bucket {$this->address()} could not be reached: {$message}");
            }
            return ['status' => $status, 'headers' => $received, 'body' => $error];
        }
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @param list<int> $statuses
     * @throws StorageException for any other answer, with S3's error code and message
     */
    private function expect(array $response, array $statuses, string $key): void
    {
        if (in_array($response['status'], $statuses, true)) {
            return;
        }
        $reason = '';
        if (preg_match('~<Code>([^<]{1,100})</Code>~', $response['body'], $code) === 1) {
            $reason = ' ' . $code[1];
            if (preg_match('~<Message>([^<]{1,300})</Message>~', $response['body'], $text) === 1) {
                $reason .= ': ' . html_entity_decode($text[1], ENT_QUOTES | ENT_XML1);
            }
        }
        if ($reason === '' && $response['status'] === 403) {
            // HEAD answers carry no body to explain themselves.
            $reason = ' (a wrong key or secret, a key without access to the bucket, or a clock that is off)';
        }
        throw new StorageException("The S3 bucket {$this->address()} answered {$response['status']}{$reason} for {$key}.");
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
