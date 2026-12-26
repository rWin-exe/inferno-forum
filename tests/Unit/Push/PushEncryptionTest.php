<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Push;

use Inferno\Push\Base64Url;
use Inferno\Push\P256;
use Inferno\Push\PushEncryption;
use Inferno\Tests\Support\PushReceiver;
use PHPUnit\Framework\TestCase;

/**
 * Message encryption against the worked example of RFC 8291 (section 5 and
 * appendix A), and the ES256 signature form JWTs need.
 */
final class PushEncryptionTest extends TestCase
{
    public function testTheExampleOfRfc8291IsReproducedExactly(): void
    {
        $senderPublic = self::decode('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
        $senderKey = P256::privateKey(self::decode('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'), $senderPublic);
        $receiverPublic = self::decode('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4');

        self::assertSame($senderPublic, P256::point($senderKey));
        self::assertSame('kyrL1jIIOHEzg3sM2ZWRHDRB62YACZhhSlknJ672kSs', Base64Url::encode(P256::sharedSecret($senderKey, $receiverPublic)));

        $body = PushEncryption::encrypt(
            'When I grow up, I want to be a watermelon',
            $receiverPublic,
            self::decode('BTBZMqHH6r4Tts7J_aSIgg'),
            [$senderKey, $senderPublic],
            self::decode('DGv6ra1nlYgDCS1FRnbzlw'),
        );
        self::assertSame(
            'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27ml'
            . 'mlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPT'
            . 'pK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN',
            Base64Url::encode($body),
        );
    }

    public function testEveryMessageUsesFreshKeysAndOnlyTheReceiverCanRead(): void
    {
        $receiver = new PushReceiver();
        $first = PushEncryption::encrypt('{"title":"Hello"}', $receiver->publicKey, $receiver->authSecret);
        $second = PushEncryption::encrypt('{"title":"Hello"}', $receiver->publicKey, $receiver->authSecret);

        self::assertNotSame($first, $second);
        self::assertSame('{"title":"Hello"}', $receiver->decrypt($first));
        self::assertSame(4096, unpack('N', substr($first, 16, 4))[1]);

        $stranger = new PushReceiver();
        $this->expectException(\RuntimeException::class);
        PushReceiver::open($first, $stranger->privateKey, $receiver->publicKey, $receiver->authSecret);
    }

    public function testMessagesMustFitOneRecordAndKeysMustBeValid(): void
    {
        $receiver = new PushReceiver();
        self::assertSame(4096, strlen(PushEncryption::encrypt(str_repeat('a', PushEncryption::MAX_PLAINTEXT), $receiver->publicKey, $receiver->authSecret)));
        foreach ([
            static fn () => PushEncryption::encrypt(str_repeat('a', PushEncryption::MAX_PLAINTEXT + 1), $receiver->publicKey, $receiver->authSecret),
            static fn () => PushEncryption::encrypt('x', $receiver->publicKey, 'short'),
            static fn () => PushEncryption::encrypt('x', "\x04" . str_repeat("\x01", 64), $receiver->authSecret),
        ] as $i => $attempt) {
            try {
                $attempt();
                self::fail("Attempt {$i} should have been refused.");
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSignaturesConvertBetweenDerAndTheJoseForm(): void
    {
        [$key, $point] = P256::generate();
        $publicKey = P256::publicKey($point);
        self::assertNotNull($publicKey);
        for ($i = 0; $i < 20; $i++) {
            $signature = P256::sign("message {$i}", $key);
            self::assertSame(64, strlen($signature));
            self::assertSame(1, openssl_verify("message {$i}", P256::rawToDer($signature), $publicKey, OPENSSL_ALGO_SHA256));
            self::assertSame($signature, P256::derToRaw(P256::rawToDer($signature)));
        }
        self::assertNull(P256::publicKey(str_repeat("\x04", 65)), 'Points off the curve are refused.');
        self::assertNull(P256::publicKey('too short'));
    }

    /** As on Windows, where PHP usually finds no openssl.cnf. OPENSSL_CONF names another one, but only when PHP starts. */
    public function testKeysAreMadeWithoutTheSystemsOpensslSettings(): void
    {
        $script = 'require $argv[1]; [$key, $point] = Inferno\Push\P256::generate();'
            . '$again = openssl_pkey_get_private(Inferno\Push\P256::export($key)); echo Inferno\Push\P256::point($again) === $point ? "same key" : "another key";';
        $process = proc_open(
            [PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 3) . '/src/autoload.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: [...getenv(), 'OPENSSL_CONF' => __DIR__ . '/missing/openssl.cnf'],
        );
        self::assertIsResource($process);
        self::assertSame(['same key', ''], [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])]);
        self::assertSame(0, proc_close($process));
    }

    private static function decode(string $text): string
    {
        return Base64Url::decode($text) ?? throw new \LogicException('Bad test vector.');
    }
}
