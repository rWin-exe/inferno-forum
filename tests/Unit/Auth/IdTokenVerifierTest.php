<?php

declare(strict_types=1);

namespace Inferno\Tests\Unit\Auth;

use Inferno\Auth\Oidc\IdTokenVerifier;
use Inferno\Auth\Oidc\JsonWebKey;
use Inferno\Auth\Oidc\OidcException;
use Inferno\Auth\Oidc\ProviderMetadata;
use Inferno\Auth\Oidc\Providers;
use Inferno\Tests\Support\TestOidcProvider as Idp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ID tokens are only believed when their signature, issuer, audience,
 * lifetime and nonce all check out; anything unusual is refused.
 */
final class IdTokenVerifierTest extends TestCase
{
    private const int NOW = 1_800_000_000;
    private const string NONCE = 'nonce-for-this-sign-in';

    public function testAcceptsAWellFormedRs256Token(): void
    {
        $claims = $this->verify(Idp::sign($this->claims(['email' => 'mira@example.test'])));
        self::assertSame('person-1', $claims['sub']);
        self::assertSame('mira@example.test', $claims['email']);
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('badClaims')]
    public function testRefusesTokensWithBadClaims(array $changes, string $reason): void
    {
        $this->expectException(OidcException::class);
        $this->expectExceptionMessageMatches($reason);
        $this->verify(Idp::sign($this->claims($changes)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function badClaims(): iterable
    {
        yield 'another issuer' => [['iss' => 'https://evil.example.test'], '/another issuer/'];
        yield 'issuer with a trailing slash' => [['iss' => Idp::ISSUER . '/'], '/another issuer/'];
        yield 'another client' => [['aud' => 'someone-else'], '/another client/'];
        yield 'several audiences without azp' => [['aud' => [Idp::CLIENT_ID, 'other']], '/another party/'];
        yield 'azp of another party' => [['azp' => 'other'], '/another party/'];
        yield 'expired' => [['exp' => self::NOW - IdTokenVerifier::LEEWAY], '/expired/'];
        yield 'no expiry' => [['exp' => null], '/expired/'];
        yield 'issued in the future' => [['iat' => self::NOW + IdTokenVerifier::LEEWAY + 1], '/future/'];
        yield 'not valid yet' => [['nbf' => self::NOW + IdTokenVerifier::LEEWAY + 1], '/not valid yet/'];
        yield 'another sign-in' => [['nonce' => 'replayed'], '/another sign-in/'];
        yield 'no nonce' => [['nonce' => null], '/another sign-in/'];
        yield 'no subject' => [['sub' => null], '/names nobody/'];
        yield 'subject with control characters' => [['sub' => "a\nb"], '/names nobody/'];
        yield 'subject too long' => [['sub' => str_repeat('x', 256)], '/names nobody/'];
    }

    public function testAcceptsSeveralAudiencesWhenTheAuthorizedPartyIsTheBoard(): void
    {
        $claims = $this->verify(Idp::sign($this->claims(['aud' => ['other', Idp::CLIENT_ID], 'azp' => Idp::CLIENT_ID])));
        self::assertSame('person-1', $claims['sub']);
    }

    public function testToleratesASmallClockDifference(): void
    {
        $claims = $this->verify(Idp::sign($this->claims(['iat' => self::NOW + 30, 'exp' => self::NOW - 30])));
        self::assertSame('person-1', $claims['sub']);
    }

    public function testRefusesAChangedPayload(): void
    {
        [$header, , $signature] = explode('.', Idp::sign($this->claims()));
        $forged = $header . '.' . Idp::encode((string) json_encode($this->claims(['sub' => 'admin']))) . '.' . $signature;
        $this->expectExceptionMessageMatches('/signature does not match/');
        $this->verify($forged);
    }

    public function testRefusesUnsignedTokens(): void
    {
        $input = Idp::encode('{"alg":"none"}') . '.' . Idp::encode((string) json_encode($this->claims())) . '.';
        try {
            $this->verify($input);
            self::fail('Accepted a token without a signature');
        } catch (OidcException) {
            $this->addToAssertionCount(1);
        }
        $this->expectExceptionMessageMatches('/algorithm the board does not accept \(none\)/');
        $this->verify($input . 'AAAA');
    }

    public function testRefusesCriticalExtensions(): void
    {
        $this->expectExceptionMessageMatches('/extensions/');
        $this->verify(Idp::sign($this->claims(), ['crit' => ['exp'], 'exp' => 1]));
    }

    public function testRefusesGarbage(): void
    {
        foreach (['', 'a.b', 'a.b.c.d', 'x.' . Idp::encode('[1]') . '.y', str_repeat('a', 16385) . '.b.c'] as $token) {
            try {
                $this->verify($token);
                self::fail("Accepted {$token}");
            } catch (OidcException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testChecksHmacTokensWithTheClientSecret(): void
    {
        $token = $this->hmac($this->claims(), 'HS256', 'the-client-secret');
        self::assertSame('person-1', IdTokenVerifier::verify($token, [], 'the-client-secret', Idp::ISSUER, Idp::CLIENT_ID, self::NONCE, self::NOW)['sub']);

        foreach (['another-secret', ''] as $secret) {
            try {
                IdTokenVerifier::verify($token, [], $secret, Idp::ISSUER, Idp::CLIENT_ID, self::NONCE, self::NOW);
                self::fail("Accepted with secret '{$secret}'");
            } catch (OidcException $e) {
                self::assertStringContainsString('signature does not match', $e->getMessage());
            }
        }
    }

    public function testAnRsaTokenCannotBePassedOffAsHmacWithThePublicKey(): void
    {
        // The classic confusion: the public key used as an HMAC secret.
        $details = openssl_pkey_get_details(Idp::key());
        self::assertIsArray($details);
        $token = $this->hmac($this->claims(), 'HS256', (string) $details['key']);
        $this->expectException(OidcException::class);
        $this->verify($token);
    }

    public function testChecksEcdsaSignatures(): void
    {
        foreach (['ES256' => 'prime256v1', 'ES384' => 'secp384r1', 'ES512' => 'secp521r1'] as $alg => $curve) {
            $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]);
            self::assertNotFalse($private);
            $details = openssl_pkey_get_details($private);
            self::assertIsArray($details);
            $size = ['ES256' => 32, 'ES384' => 48, 'ES512' => 66][$alg];
            $jwk = [
                'kty' => 'EC', 'kid' => 'ec-' . $alg, 'crv' => ['ES256' => 'P-256', 'ES384' => 'P-384', 'ES512' => 'P-521'][$alg],
                'x' => Idp::encode(str_pad($details['ec']['x'], $size, "\x00", STR_PAD_LEFT)),
                'y' => Idp::encode(str_pad($details['ec']['y'], $size, "\x00", STR_PAD_LEFT)),
            ];
            $keys = JsonWebKey::set(['keys' => [$jwk]]);
            self::assertCount(1, $keys, $alg);
            $token = Idp::sign($this->claims(), ['kid' => 'ec-' . $alg], $private, $alg);
            self::assertSame('person-1', IdTokenVerifier::verify($token, $keys, '', Idp::ISSUER, Idp::CLIENT_ID, self::NONCE, self::NOW)['sub'], $alg);
        }
    }

    public function testChecksEd25519Signatures(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $keys = JsonWebKey::set(['keys' => [['kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => 'ed', 'x' => Idp::encode(sodium_crypto_sign_publickey($pair))]]]);
        self::assertCount(1, $keys);
        $input = Idp::encode('{"alg":"EdDSA","kid":"ed"}') . '.' . Idp::encode((string) json_encode($this->claims()));
        $token = $input . '.' . Idp::encode(sodium_crypto_sign_detached($input, sodium_crypto_sign_secretkey($pair)));
        self::assertSame('person-1', IdTokenVerifier::verify($token, $keys, '', Idp::ISSUER, Idp::CLIENT_ID, self::NONCE, self::NOW)['sub']);

        $other = sodium_crypto_sign_keypair();
        $forged = $input . '.' . Idp::encode(sodium_crypto_sign_detached($input, sodium_crypto_sign_secretkey($other)));
        $this->expectExceptionMessageMatches('/signature does not match/');
        IdTokenVerifier::verify($forged, $keys, '', Idp::ISSUER, Idp::CLIENT_ID, self::NONCE, self::NOW);
    }

    public function testAsksForOtherKeysWhenNoneFits(): void
    {
        $keys = JsonWebKey::set(['keys' => [Idp::publicJwk()]]);
        self::assertFalse(IdTokenVerifier::needsOtherKeys(Idp::sign($this->claims()), $keys));
        self::assertTrue(IdTokenVerifier::needsOtherKeys(Idp::sign($this->claims(), ['kid' => 'rotated']), $keys));
        self::assertTrue(IdTokenVerifier::needsOtherKeys(Idp::sign($this->claims()), []));
        // Signed with the secret, or not a token at all: other keys would not help.
        self::assertFalse(IdTokenVerifier::needsOtherKeys($this->hmac($this->claims(), 'HS256', 's'), []));
        self::assertFalse(IdTokenVerifier::needsOtherKeys('garbage', []));

        $this->expectExceptionMessageMatches('/None of the provider\'s keys/');
        IdTokenVerifier::verify(Idp::sign($this->claims(), ['kid' => 'rotated']), $keys, '', Idp::ISSUER, Idp::CLIENT_ID, self::NONCE, self::NOW);
    }

    public function testAKeyWithoutAnIdIsTried(): void
    {
        $jwk = Idp::publicJwk();
        unset($jwk['kid']);
        $keys = JsonWebKey::set(['keys' => [$jwk]]);
        self::assertSame('person-1', IdTokenVerifier::verify(Idp::sign($this->claims()), $keys, '', Idp::ISSUER, Idp::CLIENT_ID, self::NONCE, self::NOW)['sub']);
    }

    public function testAKeyLimitedToAnotherAlgorithmIsNotUsed(): void
    {
        $keys = JsonWebKey::set(['keys' => [['alg' => 'RS512'] + Idp::publicJwk()]]);
        self::assertTrue(IdTokenVerifier::needsOtherKeys(Idp::sign($this->claims()), $keys));
    }

    public function testSkipsKeysThatAreNotForSignaturesOrTooWeak(): void
    {
        $weak = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024]);
        self::assertNotFalse($weak);
        $details = openssl_pkey_get_details($weak);
        self::assertIsArray($details);
        $good = Idp::publicJwk();
        $keys = JsonWebKey::set(['keys' => [
            ['use' => 'enc'] + $good,
            ['key_ops' => ['encrypt']] + $good,
            ['kty' => 'RSA', 'kid' => 'weak', 'n' => Idp::encode($details['rsa']['n']), 'e' => Idp::encode($details['rsa']['e'])],
            ['kty' => 'oct', 'k' => 'c2VjcmV0'],
            ['kty' => 'EC', 'crv' => 'secp256k1', 'x' => 'AA', 'y' => 'AA'],
            ['kty' => 'EC', 'crv' => 'P-256', 'x' => Idp::encode(str_repeat("\x01", 32)), 'y' => Idp::encode(str_repeat("\x02", 32))], // not on the curve
            ['kty' => 'OKP', 'crv' => 'X25519', 'x' => Idp::encode(str_repeat("\x01", 32))],
            'not a key',
            ['key_ops' => ['verify']] + $good,
        ]]);
        self::assertCount(1, $keys);
        self::assertSame(Idp::KID, $keys[0]->kid);
        self::assertSame([], JsonWebKey::set(['keys' => 'none']));
        self::assertSame([], JsonWebKey::set(null));
    }

    public function testReadsProviderConfigurations(): void
    {
        $document = [
            'issuer' => 'https://login.example.test/tenant/v2.0',
            'authorization_endpoint' => 'https://login.example.test/authorize',
            'token_endpoint' => 'https://login.example.test/token',
            'jwks_uri' => 'https://login.example.test/keys',
            'response_types_supported' => ['code', 'id_token'],
        ];
        $metadata = ProviderMetadata::fromDocument($document, 'https://login.example.test/tenant/v2.0/');
        self::assertSame('https://login.example.test/tenant/v2.0', $metadata->issuer);
        self::assertSame('client_secret_basic', $metadata->authMethod(), 'the default when a provider does not say');
        self::assertSame('client_secret_post', ProviderMetadata::fromDocument($document + ['token_endpoint_auth_methods_supported' => ['private_key_jwt', 'client_secret_post']], $document['issuer'])->authMethod());

        foreach ([
            'another issuer' => [['issuer' => 'https://evil.example.test'] + $document, '/belongs to/'],
            'no token endpoint' => [array_diff_key($document, ['token_endpoint' => 1]), '/no token_endpoint/'],
            'no code flow' => [['response_types_supported' => ['id_token']] + $document, '/authorization code flow/'],
        ] as $case => [$bad, $reason]) {
            try {
                ProviderMetadata::fromDocument($bad, $document['issuer']);
                self::fail("Accepted: {$case}");
            } catch (OidcException $e) {
                self::assertMatchesRegularExpression($reason, $e->getMessage(), $case);
            }
        }
        $this->expectExceptionMessageMatches('/accepts no client secret/');
        ProviderMetadata::fromDocument($document + ['token_endpoint_auth_methods_supported' => ['private_key_jwt']], $document['issuer'])->authMethod();
    }

    public function testNormalizesScopes(): void
    {
        self::assertSame('openid email profile', Providers::normalizeScopes('email profile'));
        self::assertSame('openid email', Providers::normalizeScopes("  email \n openid email  "));
        self::assertSame('openid groups', Providers::normalizeScopes('groups "quoted" back\\slash'));
        self::assertSame('openid', Providers::normalizeScopes(''));
        self::assertSame(12, count(explode(' ', Providers::normalizeScopes(implode(' ', array_map(static fn (int $i): string => "s{$i}", range(1, 20)))))));
    }

    /**
     * @param array<string, mixed> $changes null removes a claim
     * @return array<string, mixed>
     */
    private function claims(array $changes = []): array
    {
        $claims = ['iss' => Idp::ISSUER, 'aud' => Idp::CLIENT_ID, 'sub' => 'person-1', 'iat' => self::NOW, 'exp' => self::NOW + 300, 'nonce' => self::NONCE];
        foreach ($changes as $name => $value) {
            if ($value === null) {
                unset($claims[$name]);
            } else {
                $claims[$name] = $value;
            }
        }
        return $claims;
    }

    /**
     * @return array<string, mixed>
     */
    private function verify(string $token): array
    {
        return IdTokenVerifier::verify($token, JsonWebKey::set(['keys' => [Idp::publicJwk()]]), '', Idp::ISSUER, Idp::CLIENT_ID, self::NONCE, self::NOW);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function hmac(array $claims, string $alg, string $secret): string
    {
        $input = Idp::encode((string) json_encode(['alg' => $alg, 'typ' => 'JWT'])) . '.' . Idp::encode((string) json_encode($claims));
        return $input . '.' . Idp::encode(hash_hmac('sha' . substr($alg, 2), $input, $secret, true));
    }
}
