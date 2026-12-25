<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Storage;

use Inferno\Storage\S3\S3Client;
use Inferno\Storage\S3\S3Store;
use Inferno\Storage\StorageException;
use Inferno\Tests\Support\FakeS3;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The S3 client against a stand-in for S3 on this machine
 * (tests/Support/s3-server.php), which checks the signature's form, the
 * body's SHA-256 and the headers, and can fail on purpose.
 */
#[RequiresPhpExtension('curl')]
final class S3ClientTest extends TestCase
{
    private static ?FakeS3 $s3 = null;
    private static int $port = 0;
    private static string $dir = '';

    public static function setUpBeforeClass(): void
    {
        self::$s3 = FakeS3::start();
        self::$port = self::$s3->port;
        self::$dir = self::$s3->directory;
    }

    public static function tearDownAfterClass(): void
    {
        self::$s3?->stop();
        self::$s3 = null;
    }

    protected function setUp(): void
    {
        self::$s3?->forgetRequests();
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function client(array $settings = []): S3Client
    {
        self::assertNotNull(self::$s3);
        return S3Client::fromConfig(self::$s3->settings($settings));
    }

    /** @return list<array{method: string, path: string, range: ?string, type: ?string, expect: ?string, host: ?string, length: int}> */
    private function requests(): array
    {
        self::assertNotNull(self::$s3);
        return self::$s3->requests();
    }

    public function testStoresAndReadsObjects(): void
    {
        $store = new S3Store($this->client(), 'board/attachments/');
        $store->putContents('2026/12/a.txt', 'Hello, bucket!', 'text/plain');

        self::assertSame('Hello, bucket!', $store->get('2026/12/a.txt'));
        self::assertTrue($store->exists('2026/12/a.txt'));
        self::assertNull($store->localPath('2026/12/a.txt'));
        self::assertSame('http://127.0.0.1:' . self::$port . '/test-bucket/board/attachments/', $store->describe());

        $put = $this->requests()[0];
        self::assertSame(['PUT', '/test-bucket/board/attachments/2026/12/a.txt', 'text/plain', null], [$put['method'], $put['path'], $put['type'], $put['expect']]);

        $store->delete('2026/12/a.txt');
        self::assertFalse($store->exists('2026/12/a.txt'));
        self::assertNull($store->get('2026/12/a.txt'));
        $store->delete('2026/12/a.txt');
    }

    public function testUploadsLargeFilesFromDisk(): void
    {
        $store = new S3Store($this->client(), '');
        $source = self::$dir . '/large.bin';
        file_put_contents($source, random_bytes(3_000_000));

        $store->put('large.bin', $source, 'application/octet-stream');
        $copy = self::$dir . '/large.copy';

        self::assertTrue($store->download('large.bin', $copy));
        self::assertSame(hash_file('sha256', $source), hash_file('sha256', $copy));
        self::assertSame(['size' => 3_000_000, 'type' => 'application/octet-stream'], $this->client()->head('large.bin'));
        self::assertNull($this->requests()[0]['expect'], 'Uploads do not wait for "100 Continue".');
        self::assertFalse($store->download('missing.bin', self::$dir . '/missing.copy'));
        self::assertFileDoesNotExist(self::$dir . '/missing.copy');
    }

    public function testReadsByteRanges(): void
    {
        $store = new S3Store($this->client(), '');
        $store->putContents('range.txt', 'abcdefghij', 'text/plain');

        $part = $store->open('range.txt', 3, 4);
        $rest = $store->open('range.txt', 6);
        $whole = $store->open('range.txt');
        self::assertIsResource($part);
        self::assertIsResource($rest);
        self::assertIsResource($whole);

        self::assertSame('defg', stream_get_contents($part));
        self::assertSame('ghij', stream_get_contents($rest));
        self::assertSame('abcdefghij', stream_get_contents($whole));
        self::assertSame(['bytes=3-6', 'bytes=6-', null], array_column(array_slice($this->requests(), 1), 'range'));
        self::assertNull($store->open('missing.txt', 2, 2));
    }

    public function testAddressesBucketsByHostNameToo(): void
    {
        $client = $this->client(['endpoint' => 'http://localhost:' . self::$port, 'path_style' => false]);
        $store = new S3Store($client, 'avatars/');
        $store->putContents('0/1-sm.webp', 'image', 'image/webp');

        self::assertSame('image', $store->get('0/1-sm.webp'));
        self::assertSame('http://test-bucket.localhost:' . self::$port, $client->address());
        self::assertSame(['/avatars/0/1-sm.webp', 'test-bucket.localhost:' . self::$port], [$this->requests()[0]['path'], $this->requests()[0]['host']]);
    }

    public function testTriesAgainWhenTheServiceIsBusy(): void
    {
        $store = new S3Store($this->client(), '');
        $store->putContents('flaky/a.txt', 'kept', 'text/plain');

        self::assertSame('kept', $store->get('flaky/a.txt'));
        self::assertCount(3, $this->requests(), 'One refused upload, the upload again, the read.');
    }

    public function testGivesUpAfterThreeAttempts(): void
    {
        try {
            new S3Store($this->client(), '')->get('broken/a.txt');
            self::fail('A failing service is reported.');
        } catch (StorageException $e) {
            self::assertStringContainsString('answered 500 InternalError: We encountered an internal error', $e->getMessage());
        }
        self::assertCount(3, $this->requests());
    }

    public function testReportsRefusalsWithTheServicesReason(): void
    {
        $messages = [];
        foreach ([fn () => new S3Store($this->client(), '')->get('denied/a.txt'), fn () => new S3Store($this->client(), '')->get('moved/a.txt'), fn () => new S3Store($this->client(['key' => 'other-key']), '')->exists('a.txt'), fn () => new S3Store($this->client(['bucket' => 'other-bucket']), '')->putContents('a.txt', 'x', 'text/plain')] as $call) {
            try {
                $call();
                self::fail('The refusal is reported.');
            } catch (StorageException $e) {
                $messages[] = $e->getMessage();
            }
        }

        self::assertStringContainsString('answered 403 AccessDenied: Access Denied for denied/a.txt.', $messages[0]);
        self::assertStringContainsString('answered 301 for moved/a.txt', $messages[1], 'Redirects are not followed.');
        self::assertStringContainsString('answered 403 (a wrong key or secret', $messages[2], 'An answer to HEAD explains nothing; the message helps.');
        self::assertStringContainsString('answered 404 NoSuchBucket', $messages[3]);
        foreach ($messages as $message) {
            self::assertStringNotContainsString('test-secret', $message);
        }
    }

    public function testReportsAServiceThatCannotBeReached(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $closed = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $this->expectException(StorageException::class);
        $this->expectExceptionMessage('could not be reached');
        new S3Store($this->client(['endpoint' => 'http://127.0.0.1:' . $closed]), '')->get('a.txt');
    }

    public function testRefusesIncompleteSettings(): void
    {
        $errors = [];
        foreach ([['bucket' => ''], ['secret' => ''], ['endpoint' => 'ftp://example.com'], ['endpoint' => 'https://user:pass@example.com'], ['bucket' => 'Upper_Case']] as $settings) {
            try {
                $this->client($settings);
            } catch (StorageException $e) {
                $errors[] = $e->getMessage();
            }
        }

        self::assertCount(5, $errors);
        self::assertSame('storage.s3.bucket is not set.', $errors[0]);
        self::assertSame('storage.s3.secret is not set.', $errors[1]);
        self::assertStringContainsString('http:// or https://', $errors[2]);
        self::assertStringContainsString('without user name', $errors[3]);
        self::assertStringContainsString('lower-case letters', $errors[4]);
    }
}
