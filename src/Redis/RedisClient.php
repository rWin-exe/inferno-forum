<?php

declare(strict_types=1);

namespace Inferno\Redis;

use Inferno\Support\Value;
use SensitiveParameter;

/**
 * A small Redis client: RESP2 over TCP, TLS or a Unix socket, with password
 * or ACL authentication. It covers what a cache needs (strings with expiry,
 * deletion, scanning) without a PHP extension. The connection opens on first
 * use and closes with the request.
 */
final class RedisClient
{
    /** @var resource|null */
    private mixed $stream = null;

    public function __construct(
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 6379,
        private readonly int $database = 0,
        private readonly string $username = '',
        #[SensitiveParameter] private readonly string $password = '',
        private readonly float $timeout = 1.0,
        private readonly bool $tls = false,
    ) {
    }

    /**
     * @param array<string, mixed> $config the "redis" section of config/cache.php
     */
    public static function fromConfig(#[SensitiveParameter] array $config): self
    {
        return new self(
            host: Value::string($config['host'] ?? null, '127.0.0.1'),
            port: Value::int($config['port'] ?? null, 6379),
            database: Value::int($config['database'] ?? null),
            username: Value::string($config['username'] ?? null),
            password: Value::string($config['password'] ?? null),
            timeout: Value::float($config['timeout'] ?? null, 1.0),
            tls: Value::bool($config['tls'] ?? null),
        );
    }

    /** Where the client connects, for messages; never with credentials. */
    public function address(): string
    {
        return str_starts_with($this->host, '/') ? $this->host : ($this->tls ? 'tls://' : '') . $this->host . ':' . $this->port;
    }

    /**
     * Sends a command and returns the reply: a string, an integer, null, or a
     * list of these.
     *
     * @return string|int|list<mixed>|null
     * @throws RedisException when Redis cannot be reached or answers with an error
     */
    public function command(string ...$arguments): string|int|array|null
    {
        $this->connect();
        return $this->exchange(array_values($arguments));
    }

    /**
     * Sends several commands at once and then reads their replies, in one
     * round trip instead of one per command. A command Redis refuses (a key
     * of another type) does not stop the others: its place in the result
     * holds the RedisException.
     *
     * @param list<list<string>> $commands
     * @return list<string|int|list<mixed>|RedisException|null> the replies, in the order of the commands
     * @throws RedisException when Redis cannot be reached or the connection is lost
     */
    public function pipeline(array $commands): array
    {
        if ($commands === []) {
            return [];
        }
        $this->connect();
        $request = '';
        foreach ($commands as $arguments) {
            $request .= self::encode($arguments);
        }
        try {
            $this->send($request);
            $replies = [];
            foreach ($commands as $_) {
                try {
                    $replies[] = $this->reply();
                } catch (RedisException $e) {
                    if ($e->connectionLost) {
                        throw $e;
                    }
                    $replies[] = $e;
                }
            }
            return $replies;
        } catch (RedisException $e) {
            // Replies may still be on their way: this connection cannot be trusted any more.
            $this->disconnect();
            throw $e;
        }
    }

    public function disconnect(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    private function connect(): void
    {
        if ($this->stream !== null) {
            return;
        }
        $target = str_starts_with($this->host, '/')
            ? 'unix://' . $this->host
            : ($this->tls ? 'tls://' : 'tcp://') . $this->host . ':' . $this->port;
        $context = stream_context_create($this->tls ? ['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $this->host]] : []);
        $stream = @stream_socket_client($target, $code, $message, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            throw new RedisException("Redis at {$this->address()} cannot be reached: " . ($message !== '' ? $message : "error {$code}"));
        }
        stream_set_timeout($stream, (int) $this->timeout, (int) round(fmod($this->timeout, 1.0) * 1_000_000));
        $this->stream = $stream;

        try {
            if ($this->password !== '') {
                $this->exchange($this->username !== '' ? ['AUTH', $this->username, $this->password] : ['AUTH', $this->password]);
            }
            if ($this->database !== 0) {
                $this->exchange(['SELECT', (string) $this->database]);
            }
        } catch (RedisException $e) {
            $this->disconnect();
            throw new RedisException($e->getMessage(), true);
        }
    }

    /**
     * @param list<string> $arguments
     * @return string|int|list<mixed>|null
     */
    private function exchange(#[SensitiveParameter] array $arguments): string|int|array|null
    {
        try {
            $this->send(self::encode($arguments));
            return $this->reply();
        } catch (RedisException $e) {
            if ($e->connectionLost) {
                // Half a reply may still be on its way: this connection cannot be trusted any more.
                $this->disconnect();
            }
            throw $e;
        }
    }

    /**
     * @param list<string> $arguments
     */
    private static function encode(#[SensitiveParameter] array $arguments): string
    {
        $request = '*' . count($arguments) . "\r\n";
        foreach ($arguments as $argument) {
            $request .= '$' . strlen($argument) . "\r\n" . $argument . "\r\n";
        }
        return $request;
    }

    private function send(#[SensitiveParameter] string $request): void
    {
        for ($written = 0; $written < strlen($request); $written += $sent) {
            $sent = @fwrite($this->stream(), substr($request, $written));
            if ($sent === false || $sent === 0) {
                throw $this->lost();
            }
        }
    }

    /**
     * @return string|int|list<mixed>|null
     */
    private function reply(): string|int|array|null
    {
        $line = fgets($this->stream());
        if ($line === false || !str_ends_with($line, "\r\n")) {
            throw $this->lost();
        }
        $payload = substr($line, 1, -2);
        switch ($line[0]) {
            case '+':
                return $payload;
            case '-':
                throw new RedisException('Redis answered: ' . $payload, false);
            case ':':
                return (int) $payload;
            case '$':
                return $this->bulk((int) $payload);
            case '*':
                if ((int) $payload < 0) {
                    return null;
                }
                $items = [];
                for ($i = (int) $payload; $i > 0; $i--) {
                    $items[] = $this->reply();
                }
                return $items;
            default:
                throw new RedisException("Redis at {$this->address()} sent something that is not a reply.");
        }
    }

    private function bulk(int $length): ?string
    {
        if ($length < 0) {
            return null;
        }
        $data = '';
        while (strlen($data) < $length + 2) {
            $chunk = fread($this->stream(), max(1, $length + 2 - strlen($data)));
            if ($chunk === false || $chunk === '') {
                throw $this->lost();
            }
            $data .= $chunk;
        }
        return substr($data, 0, $length);
    }

    /** @return resource */
    private function stream()
    {
        return is_resource($this->stream) ? $this->stream : throw $this->lost();
    }

    private function lost(): RedisException
    {
        $timedOut = is_resource($this->stream) && stream_get_meta_data($this->stream)['timed_out'];
        return new RedisException("Redis at {$this->address()} " . ($timedOut ? 'did not answer in time.' : 'closed the connection.'));
    }
}
