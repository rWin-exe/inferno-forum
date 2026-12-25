<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Storage;

use Inferno\Storage\S3\S3Client;
use Inferno\Storage\S3\S3Store;
use Inferno\Storage\StorageException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The S3 client against a real S3-compatible service, when the environment
 * names one: INFERNO_TEST_S3_ENDPOINT, INFERNO_TEST_S3_REGION,
 * INFERNO_TEST_S3_BUCKET, INFERNO_TEST_S3_KEY and INFERNO_TEST_S3_SECRET
 * (INFERNO_TEST_S3_PATH_STYLE=0 for addresses with the bucket in the host
 * name). It writes only under a prefix of its own and removes what it wrote.
 * Without these variables it is skipped.
 */
#[RequiresPhpExtension('curl')]
final class S3LiveTest extends TestCase
{
    /** @var list<string> */
    private array $temporary = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->temporary, is_file(...)));
    }

    /** @return array<string, mixed> */
    private static function settings(): array
    {
        $settings = [];
        foreach (['endpoint', 'region', 'bucket', 'key', 'secret'] as $name) {
            $value = getenv('INFERNO_TEST_S3_' . strtoupper($name));
            if (!is_string($value) || $value === '') {
                self::markTestSkipped('No S3 service named (INFERNO_TEST_S3_ENDPOINT, …_REGION, …_BUCKET, …_KEY, …_SECRET).');
            }
            $settings[$name] = $value;
        }
        return $settings + ['path_style' => getenv('INFERNO_TEST_S3_PATH_STYLE') !== '0'];
    }

    public function testFilesMakeTheRoundTrip(): void
    {
        $settings = self::settings();
        $store = new S3Store(S3Client::fromConfig($settings), 'inferno-live-test-' . bin2hex(random_bytes(4)) . '/');

        $store->putContents('a/hello.txt', 'Hello, bucket!', 'text/plain; charset=utf-8');
        self::assertSame('Hello, bucket!', $store->get('a/hello.txt'));
        self::assertTrue($store->exists('a/hello.txt'));
        self::assertFalse($store->exists('a/missing.txt'));
        self::assertNull($store->get('a/missing.txt'));
        $piece = $store->open('a/hello.txt', 7, 6);
        self::assertIsResource($piece);
        self::assertSame('bucket', stream_get_contents($piece));

        $source = $this->temporary[] = (string) tempnam(sys_get_temp_dir(), 'inferno-live-');
        file_put_contents($source, random_bytes(3_000_000));
        $store->put('big.bin', $source, 'application/octet-stream');
        $copy = $this->temporary[] = (string) tempnam(sys_get_temp_dir(), 'inferno-live-');
        self::assertTrue($store->download('big.bin', $copy));
        self::assertSame(hash_file('sha256', $source), hash_file('sha256', $copy));

        $store->delete('big.bin');
        $store->delete('a/hello.txt');
        $store->delete('a/hello.txt');
        self::assertFalse($store->exists('big.bin'));
        self::assertFalse($store->exists('a/hello.txt'));
    }

    public function testAWrongSecretIsRefusedWithoutShowingIt(): void
    {
        $settings = ['secret' => 'not-the-secret-' . bin2hex(random_bytes(4))] + self::settings();
        try {
            new S3Store(S3Client::fromConfig($settings), 'inferno-live-test/')->putContents('x.txt', 'x', 'text/plain');
            self::fail('A wrong secret was accepted.');
        } catch (StorageException $e) {
            self::assertStringContainsString('403', $e->getMessage());
            self::assertStringNotContainsString((string) $settings['secret'], $e->getMessage());
        }
    }
}
