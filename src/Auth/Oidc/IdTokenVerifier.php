<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

use Inferno\Support\Value;

/**
 * Checks an ID token (OpenID Connect Core 3.1.3.7): the signature, with one
 * of the provider's keys or, for HS256/384/512, with the client secret; the
 * issuer, the audience and the authorized party; the expiry, issue and
 * not-before times with a minute of leeway; and the nonce that ties the
 * token to the sign-in this browser started. Unsigned tokens ("none") are
 * refused, and an algorithm is only ever tried with keys of its own kind.
 */
final class IdTokenVerifier
{
    public const int LEEWAY = 60;
    private const array ASYMMETRIC = ['RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'ES512', 'EdDSA'];
    private const array SYMMETRIC = ['HS256', 'HS384', 'HS512'];

    /**
     * Whether none of the given keys can check this token (the provider may
     * have rotated its keys, so the caller fetches them again).
     *
     * @param list<JsonWebKey> $keys
     */
    public static function needsOtherKeys(string $token, array $keys): bool
    {
        try {
            [$header] = self::parts($token);
        } catch (OidcException) {
            return false;
        }
        $alg = is_string($header['alg'] ?? null) ? $header['alg'] : '';
        return in_array($alg, self::ASYMMETRIC, true) && self::candidates($header, $alg, $keys) === [];
    }

    /**
     * @param list<JsonWebKey> $keys
     * @return array{sub: string, ...<string, mixed>} the claims
     * @throws OidcException
     */
    public static function verify(
        string $token,
        array $keys,
        #[\SensitiveParameter] string $clientSecret,
        string $issuer,
        string $clientId,
        string $nonce,
        int $now,
    ): array {
        [$header, $claims, $signature, $signed] = self::parts($token);
        $alg = is_string($header['alg'] ?? null) ? $header['alg'] : '';
        if (array_key_exists('crit', $header)) {
            throw new OidcException('The ID token needs extensions the board does not know.');
        }
        if (in_array($alg, self::SYMMETRIC, true)) {
            $valid = $clientSecret !== '' && hash_equals(hash_hmac('sha' . substr($alg, 2), $signed, $clientSecret, true), $signature);
        } elseif (in_array($alg, self::ASYMMETRIC, true)) {
            $candidates = self::candidates($header, $alg, $keys);
            if ($candidates === []) {
                throw new OidcException('None of the provider\'s keys fits the ID token.');
            }
            $valid = array_any($candidates, static fn (JsonWebKey $key): bool => $key->verify($alg, $signed, $signature));
        } else {
            throw new OidcException("The ID token is signed with an algorithm the board does not accept ({$alg}).");
        }
        if (!$valid) {
            throw new OidcException('The ID token\'s signature does not match.');
        }

        if (!is_string($claims['iss'] ?? null) || !hash_equals($issuer, $claims['iss'])) {
            throw new OidcException('The ID token comes from another issuer.');
        }
        $audience = $claims['aud'] ?? null;
        $audiences = is_string($audience) ? [$audience] : (is_array($audience) ? $audience : []);
        if (!in_array($clientId, $audiences, true)) {
            throw new OidcException('The ID token is meant for another client.');
        }
        $party = $claims['azp'] ?? null;
        if ((count($audiences) > 1 || $party !== null) && $party !== $clientId) {
            throw new OidcException('The ID token was issued to another party.');
        }
        $expires = self::time($claims, 'exp');
        if ($expires === null || $expires + self::LEEWAY <= $now) {
            throw new OidcException('The ID token has expired.');
        }
        $issued = self::time($claims, 'iat');
        if ($issued === null || $issued - self::LEEWAY > $now) {
            throw new OidcException('The ID token was issued in the future.');
        }
        $notBefore = self::time($claims, 'nbf');
        if (array_key_exists('nbf', $claims) && ($notBefore === null || $notBefore - self::LEEWAY > $now)) {
            throw new OidcException('The ID token is not valid yet.');
        }
        if ($nonce === '' || !is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])) {
            throw new OidcException('The ID token belongs to another sign-in.');
        }
        if (!is_string($claims['sub'] ?? null) || !ProviderKind::OpenId->isSubject($claims['sub'])) {
            throw new OidcException('The ID token names nobody.');
        }
        return $claims;
    }

    /**
     * @return array{0: array<mixed>, 1: array<string, mixed>, 2: string, 3: string} header, claims, signature, signed part
     */
    private static function parts(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || strlen($token) > 16384) {
            throw new OidcException('The ID token is not a signed JWT.');
        }
        $header = json_decode(self::decode($parts[0]), true, 16);
        $claims = json_decode(self::decode($parts[1]), true, 16);
        if (!is_array($header) || !is_array($claims) || array_is_list($claims) && $claims !== []) {
            throw new OidcException('The ID token cannot be read.');
        }
        // Claims are named; a number as a name is no claim the board reads.
        return [$header, Value::map($claims), self::decode($parts[2]), $parts[0] . '.' . $parts[1]];
    }

    /**
     * @param array<mixed> $header
     * @param list<JsonWebKey> $keys
     * @return list<JsonWebKey>
     */
    private static function candidates(array $header, string $alg, array $keys): array
    {
        $kid = is_string($header['kid'] ?? null) ? $header['kid'] : null;
        return array_values(array_filter(
            $keys,
            // A key without an ID may be the one: trying it costs one signature check.
            static fn (JsonWebKey $key): bool => $key->supports($alg) && ($kid === null || $key->kid === '' || $key->kid === $kid),
        ));
    }

    /**
     * @param array<string, mixed> $claims
     */
    private static function time(array $claims, string $name): ?float
    {
        $value = $claims[$name] ?? null;
        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    private static function decode(string $part): string
    {
        $bytes = preg_match('/^[A-Za-z0-9_-]+$/', $part) === 1 ? base64_decode(strtr($part, '-_', '+/'), true) : false;
        if ($bytes === false) {
            throw new OidcException('The ID token is not a signed JWT.');
        }
        return $bytes;
    }
}
