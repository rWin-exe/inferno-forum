<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

use Inferno\Cache\Cache;
use Inferno\Kernel\Clock;
use Inferno\Session\Session;
use Inferno\Support\Value;
use LogicException;
use SensitiveParameter;
use Time\Duration;

use function Inferno\View\absolute_route;

/**
 * Signing in with a provider: the authorization code flow with PKCE (S256)
 * and a state. Each sign-in in progress is kept in the session of the
 * browser that started it, so only that browser can finish it, only once,
 * and only within ten minutes; nobody can sign someone else in to their own
 * account by sending them a callback link.
 *
 * OpenID Connect providers say who signed in with an ID token, tied to the
 * sign-in by a nonce. Their configuration and keys are cached for an hour,
 * and the keys are fetched again (at most once a minute) when a token names
 * one the board does not know. GitHub and Discord are asked through their
 * API instead (see ProfileApi). Either way the tokens are used once and
 * dropped: only the identity is kept.
 */
final readonly class OidcService
{
    public const int FLOW_SECONDS = 600;
    private const int MAX_FLOWS = 5;
    private const string FLOWS = 'oidc_flows';

    public function __construct(
        private OidcHttp $http,
        private Providers $providers,
        private ProfileApi $profiles,
        private Cache $cache,
        private Clock $clock,
    ) {
    }

    /** The address to register at the provider as the redirect URI. */
    public function callbackUrl(): string
    {
        return absolute_route('oidc.callback');
    }

    /**
     * Fetches and checks a provider's configuration (when it is saved, and
     * whenever the cached copy has expired).
     *
     * @throws OidcException
     */
    public function discover(string $issuer, bool $fresh = false): ProviderMetadata
    {
        $key = 'oidc.metadata.' . hash('sha256', $issuer);
        $cached = $fresh ? null : $this->cache->get($key);
        if (is_array($cached)) {
            return ProviderMetadata::fromDocument($cached, $issuer);
        }
        $response = $this->http->get(rtrim($issuer, '/') . '/.well-known/openid-configuration');
        $document = json_decode($response['body'], true, 32);
        if ($response['status'] !== 200 || !is_array($document)) {
            throw new OidcException("No OpenID Connect configuration at {$issuer} (HTTP {$response['status']}).");
        }
        $metadata = ProviderMetadata::fromDocument($document, $issuer);
        $this->cache->set($key, [
            'issuer' => $metadata->issuer,
            'authorization_endpoint' => $metadata->authorizationEndpoint,
            'token_endpoint' => $metadata->tokenEndpoint,
            'jwks_uri' => $metadata->jwksUri,
            'token_endpoint_auth_methods_supported' => $metadata->authMethods,
            'authorization_response_iss_parameter_supported' => $metadata->namesItself,
        ], Duration::fromHours(1));
        return $metadata;
    }

    /**
     * Fetches a provider's configuration and keys anew (the check on the
     * admin page) and returns how many of its keys the board can use. None
     * is not an error by itself: a provider may sign with the client secret.
     *
     * @throws OidcException
     */
    public function check(string $issuer): int
    {
        $metadata = $this->discover($issuer, fresh: true);
        $metadata->authMethod();
        return count($this->keys($metadata, true, force: true));
    }

    /**
     * Asks a service with fixed addresses whether it accepts the board's client ID and secret.
     * The board redeems a code that never existed: only a client the service recognises gets to
     * hear that the code is wrong.
     *
     * @throws OidcException when the service cannot be reached or answers with something else
     */
    public function checkClient(ProviderKind $kind, string $clientId, #[SensitiveParameter] string $secret): ClientCheck
    {
        $metadata = $kind->metadata() ?? throw new LogicException('An OpenID Connect provider is checked with its configuration.');
        [$status, $answer] = $this->redeem($kind, $metadata, $clientId, $secret, 'check-' . self::random(), self::random());
        $error = is_string($answer['error'] ?? null) ? $answer['error'] : '';
        $about = is_string($answer['error_description'] ?? null) ? $answer['error_description'] : '';
        return match (true) {
            in_array($error, ['invalid_client', 'unauthorized_client', 'incorrect_client_credentials'], true) => ClientCheck::Refused,
            $error === 'redirect_uri_mismatch', str_contains($about, 'redirect_uri') => ClientCheck::RedirectUnknown,
            in_array($error, ['invalid_grant', 'bad_verification_code'], true) => ClientCheck::Accepted,
            default => throw new OidcException(self::whatWentWrong($status, $answer)),
        };
    }

    /**
     * Starts a sign-in, or with $linkUserId the connecting of a provider to a
     * signed-in member, and returns the provider address to send the browser to.
     *
     * @throws OidcException
     */
    public function begin(Provider $provider, Session $session, bool $remember, int $linkUserId = 0): string
    {
        $metadata = $this->metadata($provider);
        $metadata->authMethod(); // fail now rather than after the member signed in at the provider
        if (!$this->http->isUsableAddress($metadata->authorizationEndpoint)) {
            throw new OidcException('The provider\'s sign-in page is not served over HTTPS.');
        }
        $state = self::random();
        $nonce = self::random();
        $verifier = self::random();
        $flows = $this->flows($session);
        $flows[$state] = [
            'provider' => $provider->id,
            'nonce' => $nonce,
            'verifier' => $verifier,
            'remember' => $remember,
            'link' => $linkUserId,
            'started' => $this->clock->timestamp(),
        ];
        // A browser has no business running more than a few sign-ins at once.
        $session->set(self::FLOWS, array_slice($flows, -self::MAX_FLOWS, null, true));

        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $provider->clientId,
            'redirect_uri' => $this->callbackUrl(),
            'scope' => $provider->scopes,
            'state' => $state,
            // Comes back in the ID token, which only OpenID Connect providers send.
            ...($provider->kind === ProviderKind::OpenId ? ['nonce' => $nonce] : []),
            'code_challenge' => self::encode(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
        $endpoint = $metadata->authorizationEndpoint;
        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . $query;
    }

    /**
     * Finishes the sign-in the provider sent the browser back from.
     *
     * @param array<array-key, mixed> $query the query of the callback
     * @throws OidcFlowExpired when this browser has no such sign-in in progress
     * @throws OidcException when anything else is wrong
     */
    public function finish(Session $session, array $query): OidcResult
    {
        $state = is_string($query['state'] ?? null) ? $query['state'] : '';
        $flows = $this->flows($session);
        $flow = $flows[$state] ?? null;
        // Single use: the sign-in is gone, whatever happens next.
        unset($flows[$state]);
        $session->set(self::FLOWS, $flows);
        if ($flow === null) {
            throw new OidcFlowExpired('No sign-in with this state is in progress in this browser.');
        }
        $provider = $this->providers->findEnabled($flow['provider']) ?? throw new OidcException('The provider has been switched off.');
        try {
            return $this->complete($provider, $flow, $query);
        } catch (OidcException $e) {
            throw new OidcException($e->getMessage(), $provider->name);
        }
    }

    /**
     * @param array{provider: int, nonce: string, verifier: string, remember: bool, link: int, started: int} $flow
     * @param array<array-key, mixed> $query
     */
    private function complete(Provider $provider, array $flow, array $query): OidcResult
    {
        if (isset($query['error'])) {
            $error = is_string($query['error']) ? substr($query['error'], 0, 64) : 'error';
            throw new OidcException($error === 'access_denied' ? 'access_denied' : "The provider answered with an error ({$error}).");
        }
        $metadata = $this->metadata($provider);
        // RFC 9207: an answer that names its provider must name the right one, and one that comes
        // from a provider that always does so must not leave it out.
        if (isset($query['iss']) ? $query['iss'] !== $metadata->issuer : $metadata->namesItself) {
            throw new OidcException(isset($query['iss']) ? 'The answer names another provider.' : 'The answer does not say which provider it comes from.');
        }
        $code = is_string($query['code'] ?? null) ? $query['code'] : '';
        if ($code === '' || strlen($code) > 4096) {
            throw new OidcException('The provider sent no code.');
        }

        $secret = $this->providers->secret($provider);
        if ($secret === '') {
            throw new OidcException('The client secret cannot be read any more (app.key was replaced?); enter it again.');
        }
        [$status, $tokens] = $this->redeem($provider->kind, $metadata, $provider->clientId, $secret, $code, $flow['verifier']);
        // GitHub also reports what went wrong in an answer that looks fine otherwise.
        if ($status !== 200 || $tokens === [] || isset($tokens['error'])) {
            throw new OidcException('The provider handed out no tokens: ' . self::whatWentWrong($status, $tokens));
        }
        $profile = $provider->kind === ProviderKind::OpenId
            ? $this->profileFromIdToken($provider, $metadata, $secret, $tokens['id_token'] ?? null, $flow['nonce'])
            : $this->profiles->read($provider->kind, is_string($tokens['access_token'] ?? null) ? $tokens['access_token'] : '');
        return new OidcResult($provider, $profile, $flow['remember'], $flow['link']);
    }

    /** Where a provider's pages and endpoints are: fixed, or as the provider publishes them. */
    private function metadata(Provider $provider): ProviderMetadata
    {
        return $provider->kind->metadata() ?? $this->discover($provider->issuer);
    }

    /**
     * Trades the code from the provider's answer for tokens.
     *
     * @return array{int, array<array-key, mixed>} the status and the answer; empty when that is no JSON object
     */
    private function redeem(ProviderKind $kind, ProviderMetadata $metadata, string $clientId, #[SensitiveParameter] string $secret, #[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): array
    {
        $fields = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->callbackUrl(),
            'code_verifier' => $verifier,
        ];
        $headers = $kind->headers();
        if ($metadata->authMethod() === 'client_secret_basic') {
            // RFC 6749 2.3.1: both parts form-encoded, then Base64.
            $headers['Authorization'] = 'Basic ' . base64_encode(urlencode($clientId) . ':' . urlencode($secret));
        } else {
            $fields['client_id'] = $clientId;
            $fields['client_secret'] = $secret;
        }
        $response = $this->http->post($metadata->tokenEndpoint, $fields, $headers);
        $answer = json_decode($response['body'], true, 16);
        return [$response['status'], is_array($answer) ? $answer : []];
    }

    /**
     * What a token endpoint says is wrong, in a few words for the log and the Admin CP.
     *
     * @param array<array-key, mixed> $answer
     */
    private static function whatWentWrong(int $status, array $answer): string
    {
        return is_string($answer['error'] ?? null) ? substr($answer['error'], 0, 64) . " (HTTP {$status})" : "HTTP {$status}";
    }

    private function profileFromIdToken(Provider $provider, ProviderMetadata $metadata, #[SensitiveParameter] string $secret, mixed $idToken, string $nonce): Profile
    {
        if (!is_string($idToken)) {
            throw new OidcException('The provider sent no ID token (is "openid" among the scopes?).');
        }
        $keys = $this->keys($metadata, false);
        if (IdTokenVerifier::needsOtherKeys($idToken, $keys)) {
            $keys = $this->keys($metadata, true);
        }
        $claims = IdTokenVerifier::verify($idToken, $keys, $secret, $metadata->issuer, $provider->clientId, $nonce, $this->clock->timestamp());
        $verified = $claims['email_verified'] ?? null;
        return Profile::of(
            $claims['sub'],
            $claims['email'] ?? null,
            $verified === true || $verified === 'true',
            [$claims['preferred_username'] ?? null, $claims['nickname'] ?? null, $claims['given_name'] ?? null, $claims['name'] ?? null],
        );
    }

    /**
     * @return list<JsonWebKey>
     */
    private function keys(ProviderMetadata $metadata, bool $fresh, bool $force = false): array
    {
        $key = 'oidc.keys.' . hash('sha256', $metadata->jwksUri);
        $cached = $this->cache->get($key);
        // Fetched again when asked to, but at most once a minute for sign-ins.
        if (!$force && is_array($cached) && (!$fresh || $this->cache->get($key . '.recent') !== null)) {
            return JsonWebKey::set($cached);
        }
        $response = $this->http->get($metadata->jwksUri);
        $document = json_decode($response['body'], true, 16);
        if ($response['status'] !== 200 || !is_array($document)) {
            throw new OidcException("The provider's keys could not be fetched (HTTP {$response['status']}).");
        }
        $this->cache->set($key, $document, Duration::fromHours(1));
        $this->cache->set($key . '.recent', true, Duration::fromMinutes(1));
        return JsonWebKey::set($document);
    }

    /**
     * The sign-ins in progress in this browser, without those that ran out of time.
     *
     * @return array<string, array{provider: int, nonce: string, verifier: string, remember: bool, link: int, started: int}>
     */
    private function flows(Session $session): array
    {
        $flows = $session->get(self::FLOWS, []);
        $now = $this->clock->timestamp();
        $valid = [];
        foreach (is_array($flows) ? $flows : [] as $state => $flow) {
            if (is_string($state) && is_array($flow) && is_int($flow['started'] ?? null) && $now - $flow['started'] <= self::FLOW_SECONDS
                && is_int($flow['provider'] ?? null) && is_string($flow['nonce'] ?? null) && is_string($flow['verifier'] ?? null)) {
                $valid[$state] = [
                    'provider' => $flow['provider'],
                    'nonce' => $flow['nonce'],
                    'verifier' => $flow['verifier'],
                    'remember' => (bool) ($flow['remember'] ?? false),
                    'link' => Value::int($flow['link'] ?? null),
                    'started' => $flow['started'],
                ];
            }
        }
        return $valid;
    }

    private static function random(): string
    {
        return self::encode(random_bytes(32));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
