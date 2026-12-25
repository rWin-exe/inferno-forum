<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Security;

use Inferno\Security\WebAuthn\Cbor;
use Inferno\Security\WebAuthn\CoseKey;
use Inferno\Security\WebAuthn\RelyingParty;
use Inferno\Security\WebAuthn\WebAuthnException;
use Inferno\Tests\Support\CborBytes;
use Inferno\Tests\Support\SoftwareAuthenticator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WebAuthnTest extends TestCase
{
    public function testCborDecodesWhatAuthenticatorsSend(): void
    {
        self::assertSame(0, Cbor::decode("\x00"));
        self::assertSame(23, Cbor::decode("\x17"));
        self::assertSame(500, Cbor::decode("\x19\x01\xf4"));
        self::assertSame(-7, Cbor::decode("\x26"));
        self::assertSame(-257, Cbor::decode("\x39\x01\x00"));
        self::assertSame([true, false, null], Cbor::decode("\x83\xf5\xf4\xf6"));
        self::assertSame(
            ['fmt' => 'none', 'attStmt' => [], 'authData' => "\x01\x02"],
            Cbor::decode(SoftwareAuthenticator::cbor(['fmt' => 'none', 'attStmt' => [], 'authData' => new CborBytes("\x01\x02")])),
        );
        $offset = 0;
        self::assertSame(1, Cbor::decodeAt("\x01\x02", $offset));
        self::assertSame(1, $offset);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function malformed(): iterable
    {
        yield 'empty' => [''];
        yield 'trailing data' => ["\x01\x02"];
        yield 'truncated string' => ["\x45abc"];
        yield 'truncated length' => ["\x19\x01"];
        yield 'indefinite length' => ["\x5f\x41a\xff"];
        yield 'huge array count' => ["\x9a\x7f\xff\xff\xff"];
        yield 'duplicate key' => ["\xa2\x01\x01\x01\x02"];
        yield 'float' => ["\xf9\x3c\x00"];
        yield 'map as key' => ["\xa1\xa0\x01"];
        yield 'too deep' => [str_repeat("\x81", 40) . "\x00"];
    }

    #[DataProvider('malformed')]
    public function testCborRefusesMalformedInput(string $data): void
    {
        $this->expectException(WebAuthnException::class);
        Cbor::decode($data);
    }

    public function testEs256SignaturesVerify(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        $ec = openssl_pkey_get_details($key)['ec'];
        $cose = CoseKey::fromCbor(SoftwareAuthenticator::cbor([1 => 2, 3 => -7, -1 => 1,
            -2 => new CborBytes(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)), -3 => new CborBytes(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))]));
        openssl_sign('signed data', $signature, $key, OPENSSL_ALGO_SHA256);
        self::assertTrue($cose->verify('signed data', (string) $signature));
        self::assertFalse($cose->verify('other data', (string) $signature));
    }

    public function testEd25519SignaturesVerify(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $cose = CoseKey::fromCbor(SoftwareAuthenticator::cbor([1 => 1, 3 => -8, -1 => 6, -2 => new CborBytes(sodium_crypto_sign_publickey($pair))]));
        $signature = sodium_crypto_sign_detached('signed data', sodium_crypto_sign_secretkey($pair));
        self::assertTrue($cose->verify('signed data', $signature));
        self::assertFalse($cose->verify('signed data', str_repeat("\0", 64)));
        self::assertFalse($cose->verify('signed data', 'short'));
    }

    public function testRs256SignaturesVerify(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $cose = CoseKey::fromCbor(SoftwareAuthenticator::cbor([1 => 3, 3 => -257, -1 => new CborBytes($rsa['n']), -2 => new CborBytes($rsa['e'])]));
        openssl_sign('signed data', $signature, $key, OPENSSL_ALGO_SHA256);
        self::assertTrue($cose->verify('signed data', (string) $signature));
        self::assertFalse($cose->verify('other data', (string) $signature));
    }

    public function testPasskeysAreOfferedOnlyWhereBrowsersAllowThem(): void
    {
        self::assertTrue(RelyingParty::fromUrl('https://forum.example', 'Board')->supported());
        self::assertTrue(RelyingParty::fromUrl('http://localhost:8080', 'Board')->supported());
        self::assertFalse(RelyingParty::fromUrl('http://forum.example', 'Board')->supported());
        self::assertFalse(RelyingParty::fromUrl('http://127.0.0.1:8080', 'Board')->supported());
        self::assertFalse(RelyingParty::fromUrl('https://[::1]', 'Board')->supported());
        $party = RelyingParty::fromUrl('https://Forum.Example:8443/board/', 'Board');
        self::assertSame(['forum.example', 'https://forum.example:8443'], [$party->id, $party->origin]);
    }

    /**
     * @return iterable<string, array{0: array<int, mixed>}>
     */
    public static function unsupportedKeys(): iterable
    {
        yield 'ES384' => [[1 => 2, 3 => -35, -1 => 2, -2 => new CborBytes(str_repeat('x', 48)), -3 => new CborBytes(str_repeat('y', 48))]];
        yield 'P-256 point of the wrong size' => [[1 => 2, 3 => -7, -1 => 1, -2 => new CborBytes('short'), -3 => new CborBytes(str_repeat('y', 32))]];
        yield 'small RSA modulus' => [[1 => 3, 3 => -257, -1 => new CborBytes(str_repeat("\x01", 64)), -2 => new CborBytes("\x01\x00\x01")]];
        yield 'Ed448' => [[1 => 1, 3 => -8, -1 => 7, -2 => new CborBytes(str_repeat('x', 57))]];
        yield 'mismatched type and algorithm' => [[1 => 3, 3 => -7, -1 => 1]];
    }

    /**
     * @param array<int, mixed> $map
     */
    #[DataProvider('unsupportedKeys')]
    public function testUnsupportedOrBrokenKeysAreRefused(array $map): void
    {
        $this->expectException(WebAuthnException::class);
        CoseKey::fromCbor(SoftwareAuthenticator::cbor($map));
    }
}
