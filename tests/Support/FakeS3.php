<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * A stand-in for S3 on this machine (tests/Support/s3-server.php under PHP's
 * built-in server), with its own directory for the objects and the log of
 * requests. It answers for the bucket "test-bucket" to the key "test-key".
 */
final class FakeS3
{
    private const string PREFIX = 'inferno-s3-';

    /**
     * @param resource $process
     */
    private function __construct(
        public readonly string $directory,
        public readonly int $port,
        private mixed $process,
    ) {
    }

    public static function start(): self
    {
        $directory = sys_get_temp_dir() . '/' . self::PREFIX . bin2hex(random_bytes(6));
        mkdir($directory);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        Assert::assertNotFalse($probe);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/s3-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['INFERNO_FAKE_S3_DIR' => $directory] + getenv(),
        );
        Assert::assertIsResource($process);
        $deadline = microtime(true) + 5;
        while (@fsockopen('127.0.0.1', $port) === false) {
            if (microtime(true) > $deadline) {
                Assert::fail('The S3 test server did not start.');
            }
            usleep(20_000);
        }
        return new self($directory, $port, $process);
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        // Only this server's own directory under the system's temporary directory: files, and the one directory of objects.
        if (str_starts_with($this->directory, sys_get_temp_dir() . '/' . self::PREFIX) && is_dir($this->directory)) {
            foreach ([...glob($this->directory . '/objects/*') ?: [], ...glob($this->directory . '/*') ?: []] as $file) {
                is_dir($file) ? @rmdir($file) : @unlink($file);
            }
            @rmdir($this->directory . '/objects');
            @rmdir($this->directory);
        }
    }

    /**
     * Settings for the bucket, as config/storage.php's "s3" part holds them.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public function settings(array $overrides = []): array
    {
        return $overrides + [
            'endpoint' => 'http://127.0.0.1:' . $this->port,
            'region' => 'test-region',
            'bucket' => 'test-bucket',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'timeout' => 10,
        ];
    }

    /** @return list<array{method: string, path: string, range: ?string, type: ?string, expect: ?string, host: ?string, length: int}> */
    public function requests(): array
    {
        $lines = file($this->directory . '/log.jsonl', FILE_IGNORE_NEW_LINES) ?: [];
        return array_map(static fn (string $line): array => json_decode($line, true), $lines);
    }

    public function forgetRequests(): void
    {
        @unlink($this->directory . '/log.jsonl');
    }
}
