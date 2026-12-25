<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Storage;

use Inferno\Storage\S3\Signature;
use PHPUnit\Framework\TestCase;

/**
 * Signature Version 4 against the worked examples in AWS's S3 documentation
 * ("Signature Calculations for the Authorization Header"): the same keys,
 * date and requests must give the published signatures.
 */
final class SignatureTest extends TestCase
{
    private const string HOST = 'examplebucket.s3.amazonaws.com';

    private function signature(string $token = ''): Signature
    {
        return new Signature('AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1', $token);
    }

    private static function time(): int
    {
        return gmmktime(0, 0, 0, 5, 24, 2013);
    }

    /**
     * @param array<string, string> $headers
     */
    private static function signed(array $headers): string
    {
        self::assertSame(1, preg_match('/Signature=([0-9a-f]{64})$/', $headers['authorization'], $m));
        return $m[1];
    }

    public function testGetObjectWithARange(): void
    {
        $headers = $this->signature()->sign('GET', '/test.txt', [], ['Host' => self::HOST, 'Range' => 'bytes=0-9'], Signature::EMPTY_BODY, self::time());

        self::assertSame('f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', self::signed($headers));
        self::assertSame(
            'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request, SignedHeaders=host;range;x-amz-content-sha256;x-amz-date, Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
            $headers['authorization'],
        );
        self::assertSame('20130524T000000Z', $headers['x-amz-date']);
        self::assertSame(Signature::EMPTY_BODY, $headers['x-amz-content-sha256']);
    }

    public function testPutObjectSignsTheBodyAndEncodesThePath(): void
    {
        $headers = $this->signature()->sign(
            'PUT',
            '/test$file.text',
            [],
            ['Host' => self::HOST, 'Date' => 'Fri, 24 May 2013 00:00:00 GMT', 'x-amz-storage-class' => 'REDUCED_REDUNDANCY'],
            hash('sha256', 'Welcome to Amazon S3.'),
            self::time(),
        );

        self::assertSame('98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd', self::signed($headers));
        self::assertStringContainsString('SignedHeaders=date;host;x-amz-content-sha256;x-amz-date;x-amz-storage-class,', $headers['authorization']);
    }

    public function testQueryParametersAreSortedAndEncoded(): void
    {
        $lifecycle = $this->signature()->sign('GET', '/', ['lifecycle' => ''], ['Host' => self::HOST], Signature::EMPTY_BODY, self::time());
        $list = $this->signature()->sign('GET', '/', ['prefix' => 'J', 'max-keys' => '2'], ['Host' => self::HOST], Signature::EMPTY_BODY, self::time());

        self::assertSame('fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543', self::signed($lifecycle));
        self::assertSame('34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', self::signed($list));
    }

    public function testATemporaryTokenIsSentAndSigned(): void
    {
        $plain = $this->signature()->sign('GET', '/test.txt', [], ['Host' => self::HOST], Signature::EMPTY_BODY, self::time());
        $headers = $this->signature('session-token')->sign('GET', '/test.txt', [], ['Host' => self::HOST], Signature::EMPTY_BODY, self::time());

        self::assertSame('session-token', $headers['x-amz-security-token']);
        self::assertStringContainsString('SignedHeaders=host;x-amz-content-sha256;x-amz-date;x-amz-security-token,', $headers['authorization']);
        self::assertNotSame(self::signed($plain), self::signed($headers));
    }

    public function testEveryPartOfTheRequestChangesTheSignature(): void
    {
        $base = fn (string $method = 'GET', string $path = '/a.txt', string $host = self::HOST, string $body = Signature::EMPTY_BODY, int $time = 0): string
            => self::signed($this->signature()->sign($method, $path, [], ['host' => $host], $body, self::time() + $time));

        $original = $base();
        self::assertNotSame($original, $base(method: 'DELETE'));
        self::assertNotSame($original, $base(path: '/b.txt'));
        self::assertNotSame($original, $base(host: 'otherbucket.s3.amazonaws.com'));
        self::assertNotSame($original, $base(body: hash('sha256', 'x')));
        self::assertNotSame($original, $base(time: 1));
    }

    public function testPathsAreEncodedOncePerPart(): void
    {
        self::assertSame('/bucket/2026/12/a%20b%24c~d.jpg', Signature::encodePath('/bucket/2026/12/a b$c~d.jpg'));
        self::assertSame('a=%2F&b=x%20y', Signature::encodeQuery(['b' => 'x y', 'a' => '/']));
    }
}
