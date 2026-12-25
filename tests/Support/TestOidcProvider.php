<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Auth\Oidc\OidcHttp;
use Inferno\Kernel\Clock;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Assert;

/**
 * An OpenID Connect provider inside the test process, in place of the
 * network. It serves its configuration and keys, plays its own sign-in page
 * (approve() and deny()), and at its token endpoint checks what a real
 * provider checks: the client's credentials, a code it issued once, the
 * redirect address, and the PKCE verifier. ID tokens are signed with RS256.
 */
final class TestOidcProvider implements OidcHttp
{
    public const string ISSUER = 'https://id.example.test';
    public const string CLIENT_ID = 'board-client';
    public const string SECRET = 'client-secret-for-tests';
    public const string KID = 'test-rsa-1';

    /** Every request the board made, oldest first: [method, url, fields, headers]. */
    public array $requests = [];
    /** When not 200, every answer has this status (the provider is down). */
    public int $outage = 200;
    /** Changes the next ID token's claims (null removes one). */
    public array $tamper = [];
    /** Discovery fields to change, e.g. a token endpoint that only takes client_secret_post. */
    public array $discovery = [];

    /** @var array<string, array{subject: string, claims: array<string, mixed>, challenge: string, redirect: string, nonce: string}> */
    private array $codes = [];

    private static ?OpenSSLAsymmetricKey $key = null;

    public function __construct(private readonly Clock $clock)
    {
    }

    public function get(string $url, array $headers = []): array
    {
        $this->requests[] = ['GET', $url, [], $headers];
        if ($this->outage !== 200) {
            return ['status' => $this->outage, 'body' => 'down'];
        }
        return match ($url) {
            self::ISSUER . '/.well-known/openid-configuration' => self::json([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER . '/authorize',
                'token_endpoint' => self::ISSUER . '/token',
                'jwks_uri' => self::ISSUER . '/jwks',
                'response_types_supported' => ['code'],
                'subject_types_supported' => ['public'],
                'id_token_signing_alg_values_supported' => ['RS256'],
                'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
                ...$this->discovery,
            ]),
            self::ISSUER . '/jwks' => self::json(['keys' => [self::publicJwk()]]),
            default => ['status' => 404, 'body' => 'not found'],
        };
    }

    public function post(string $url, array $fields, array $headers = []): array
    {
        $this->requests[] = ['POST', $url, $fields, $headers];
        if ($this->outage !== 200) {
            return ['status' => $this->outage, 'body' => 'down'];
        }
        if ($url !== self::ISSUER . '/token') {
            return ['status' => 404, 'body' => 'not found'];
        }
        $basic = 'Basic ' . base64_encode(urlencode(self::CLIENT_ID) . ':' . urlencode(self::SECRET));
        $authenticated = ($headers['Authorization'] ?? '') === $basic
            || (($fields['client_id'] ?? '') === self::CLIENT_ID && ($fields['client_secret'] ?? '') === self::SECRET);
        if (!$authenticated) {
            return self::json(['error' => 'invalid_client'], 401);
        }
        $code = (string) ($fields['code'] ?? '');
        $grant = $this->codes[$code] ?? null;
        unset($this->codes[$code]); // codes work once
        if ($grant === null || ($fields['grant_type'] ?? '') !== 'authorization_code' || ($fields['redirect_uri'] ?? '') !== $grant['redirect']) {
            return self::json(['error' => 'invalid_grant'], 400);
        }
        if (!hash_equals($grant['challenge'], self::encode(hash('sha256', (string) ($fields['code_verifier'] ?? ''), true)))) {
            return self::json(['error' => 'invalid_grant', 'error_description' => 'PKCE verification failed'], 400);
        }
        $now = $this->clock->timestamp();
        $claims = [
            'iss' => self::ISSUER,
            'aud' => self::CLIENT_ID,
            'sub' => $grant['subject'],
            'iat' => $now,
            'exp' => $now + 300,
            'nonce' => $grant['nonce'],
            ...$grant['claims'],
        ];
        foreach ($this->tamper as $name => $value) {
            if ($value === null) {
                unset($claims[$name]);
            } else {
                $claims[$name] = $value;
            }
        }
        return self::json(['access_token' => 'at-' . bin2hex(random_bytes(8)), 'token_type' => 'Bearer', 'id_token' => self::sign($claims)]);
    }

    public function isUsableAddress(string $url): bool
    {
        return str_starts_with($url, 'https://');
    }

    /**
     * The person signs in at the provider as $subject and is sent back to the
     * board. Returns the callback address to request.
     *
     * @param array<string, mixed> $claims more claims for the ID token (email, email_verified, …)
     */
    public function approve(string $authorizationUrl, string $subject, array $claims = []): string
    {
        $query = $this->authorizationRequest($authorizationUrl);
        $code = bin2hex(random_bytes(12));
        $this->codes[$code] = [
            'subject' => $subject,
            'claims' => $claims,
            'challenge' => $query['code_challenge'],
            'redirect' => $query['redirect_uri'],
            'nonce' => $query['nonce'],
        ];
        return self::callback($query['redirect_uri'], ['code' => $code, 'state' => $query['state'], 'iss' => self::ISSUER]);
    }

    /** The person declines at the provider. */
    public function deny(string $authorizationUrl): string
    {
        $query = $this->authorizationRequest($authorizationUrl);
        return self::callback($query['redirect_uri'], ['error' => 'access_denied', 'state' => $query['state']]);
    }

    /**
     * A signed JWT. With $key null the provider's own RSA key signs (RS256).
     *
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $header more header fields
     */
    public static function sign(array $claims, array $header = [], ?OpenSSLAsymmetricKey $key = null, string $alg = 'RS256'): string
    {
        $header = ['alg' => $alg, 'typ' => 'JWT', ...($key === null ? ['kid' => self::KID] : []), ...$header];
        $input = self::encode((string) json_encode($header)) . '.' . self::encode((string) json_encode($claims));
        $digest = match (substr($alg, 2)) {
            '384' => OPENSSL_ALGO_SHA384,
            '512' => OPENSSL_ALGO_SHA512,
            default => OPENSSL_ALGO_SHA256,
        };
        Assert::assertTrue(openssl_sign($input, $signature, $key ?? self::key(), $digest));
        if (str_starts_with($alg, 'ES')) {
            $signature = self::rawEcSignature($signature, ['256' => 32, '384' => 48, '512' => 66][substr($alg, 2)]);
        }
        return $input . '.' . self::encode($signature);
    }

    /** The provider's public key as a JWK. */
    public static function publicJwk(): array
    {
        $details = openssl_pkey_get_details(self::key());
        Assert::assertIsArray($details);
        return ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => self::KID, 'n' => self::encode($details['rsa']['n']), 'e' => self::encode($details['rsa']['e'])];
    }

    public static function key(): OpenSSLAsymmetricKey
    {
        if (self::$key === null) {
            $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            Assert::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
            self::$key = $key;
        }
        return self::$key;
    }

    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** OpenSSL's DER signature as the r‖s a JWS carries. */
    public static function rawEcSignature(string $der, int $size): string
    {
        $offset = 2 + (ord($der[1]) & 0x80 ? ord($der[1]) & 0x7f : 0);
        $parts = '';
        for ($i = 0; $i < 2; $i++) {
            Assert::assertSame(0x02, ord($der[$offset]));
            $length = ord($der[$offset + 1]);
            $parts .= str_pad(ltrim(substr($der, $offset + 2, $length), "\x00"), $size, "\x00", STR_PAD_LEFT);
            $offset += 2 + $length;
        }
        return $parts;
    }

    /**
     * @return array{state: string, nonce: string, code_challenge: string, redirect_uri: string}
     */
    private function authorizationRequest(string $authorizationUrl): array
    {
        Assert::assertStringStartsWith(self::ISSUER . '/authorize?', $authorizationUrl);
        parse_str((string) parse_url($authorizationUrl, PHP_URL_QUERY), $query);
        Assert::assertSame('code', $query['response_type'] ?? null);
        Assert::assertSame(self::CLIENT_ID, $query['client_id'] ?? null);
        Assert::assertSame('S256', $query['code_challenge_method'] ?? null);
        Assert::assertStringContainsString('openid', (string) ($query['scope'] ?? ''));
        foreach (['state', 'nonce', 'code_challenge', 'redirect_uri'] as $name) {
            Assert::assertIsString($query[$name] ?? null);
            Assert::assertNotSame('', $query[$name]);
        }
        /** @var array{state: string, nonce: string, code_challenge: string, redirect_uri: string} $query */
        return $query;
    }

    /**
     * @param array<string, string> $query
     */
    private static function callback(string $redirectUri, array $query): string
    {
        $path = (string) parse_url($redirectUri, PHP_URL_PATH);
        return $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array{status: int, body: string}
     */
    private static function json(array $data, int $status = 200): array
    {
        return ['status' => $status, 'body' => (string) json_encode($data)];
    }
}
