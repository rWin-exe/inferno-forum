<?php

declare(strict_types=1);

namespace Inferno\Tests\Support;

use Inferno\Auth\Oidc\OidcHttp;
use Inferno\Auth\Oidc\ProviderKind;
use LogicException;
use PHPUnit\Framework\Assert;

/**
 * GitHub or Discord inside the test process, as far as signing in needs
 * them: the page where people agree (approve()), the token endpoint, and the
 * API that says who they are. It answers the way their documentation
 * describes, and checks what they check: the client's credentials, a code
 * that works once, the redirect address, the PKCE verifier and the token.
 */
final class TestProfileService implements OidcHttp
{
    public const string CLIENT_ID = '112233445566778899';
    public const string SECRET = 'service-secret-for-tests';

    /** Every request the board made, oldest first: [method, url, fields, headers]. */
    public array $requests = [];
    /** Answers to give instead of the real ones, by address: [status, body]. */
    public array $instead = [];
    /** What the API says about the person who signs in. */
    public array $profile;
    /** GitHub only: their addresses. */
    public array $emails = [];
    /** Whether the board's redirect address is entered at the service. */
    public bool $knowsRedirect = true;
    /** Access tokens handed out. */
    public array $tokens = [];

    private ProviderKind $kind;
    /** @var array<string, array{challenge: string, redirect: string}> */
    private array $codes = [];

    public function __construct(ProviderKind $kind)
    {
        $this->become($kind);
    }

    /** Plays the other service from now on. */
    public function become(ProviderKind $kind): void
    {
        $this->kind = $kind;
        $this->profile = match ($kind) {
            ProviderKind::GitHub => ['login' => 'octo-mira', 'id' => 5839201, 'node_id' => 'MDQ6VXNlcjU4MzkyMDE=', 'name' => 'Mira K.', 'email' => null],
            ProviderKind::Discord => ['id' => '80351110224678912', 'username' => 'mira_k', 'global_name' => 'Mira', 'discriminator' => '0', 'email' => 'Mira@Example.test', 'verified' => true],
            ProviderKind::OpenId => throw new LogicException('See TestOidcProvider.'),
        };
        $this->emails = [
            ['email' => 'mira@example.test', 'primary' => true, 'verified' => true, 'visibility' => 'private'],
            ['email' => '5839201+octo-mira@users.noreply.github.com', 'primary' => false, 'verified' => true, 'visibility' => null],
        ];
    }

    public function get(string $url, array $headers = []): array
    {
        $this->requests[] = ['GET', $url, [], $headers];
        if (isset($this->instead[$url])) {
            return ['status' => $this->instead[$url][0], 'body' => $this->instead[$url][1]];
        }
        if (!in_array(substr($headers['Authorization'] ?? '', strlen('Bearer ')), $this->tokens, true)) {
            return self::json(['message' => 'Bad credentials'], 401);
        }
        return match ([$this->kind, $url]) {
            [ProviderKind::GitHub, 'https://api.github.com/user'] => self::json($this->profile),
            [ProviderKind::GitHub, 'https://api.github.com/user/emails?per_page=100'] => self::json($this->emails),
            [ProviderKind::Discord, 'https://discord.com/api/v10/users/@me'] => self::json($this->profile),
            default => self::json(['message' => 'Not Found'], 404),
        };
    }

    public function post(string $url, array $fields, array $headers = []): array
    {
        $this->requests[] = ['POST', $url, $fields, $headers];
        if (isset($this->instead[$url])) {
            return ['status' => $this->instead[$url][0], 'body' => $this->instead[$url][1]];
        }
        Assert::assertSame($this->kind === ProviderKind::GitHub ? 'https://github.com/login/oauth/access_token' : 'https://discord.com/api/oauth2/token', $url);
        $basic = 'Basic ' . base64_encode(self::CLIENT_ID . ':' . self::SECRET);
        $known = $this->kind === ProviderKind::GitHub
            ? ($fields['client_id'] ?? '') === self::CLIENT_ID && ($fields['client_secret'] ?? '') === self::SECRET
            : ($headers['Authorization'] ?? '') === $basic;
        $grant = $this->codes[$fields['code'] ?? ''] ?? null;
        unset($this->codes[$fields['code'] ?? '']); // codes work once
        $error = match (true) {
            !$known => 'client',
            !$this->knowsRedirect => 'redirect',
            $grant === null, $grant['redirect'] !== ($fields['redirect_uri'] ?? ''),
            !hash_equals($grant['challenge'], TestOidcProvider::encode(hash('sha256', (string) ($fields['code_verifier'] ?? ''), true))) => 'code',
            default => null,
        };
        if ($error !== null) {
            return $this->refuse($error);
        }
        $this->tokens[] = $token = 'token-' . bin2hex(random_bytes(12));
        return self::json($this->kind === ProviderKind::GitHub
            ? ['access_token' => $token, 'scope' => 'user:email', 'token_type' => 'bearer']
            : ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => 604800, 'refresh_token' => 'refresh-' . $token, 'scope' => 'identify email']);
    }

    public function isUsableAddress(string $url): bool
    {
        return str_starts_with($url, 'https://');
    }

    /**
     * The person agrees at the service and is sent back to the board.
     * Returns the callback address to request.
     *
     * @param array<string, string|null> $changes parts of the answer to change, null to leave one out
     */
    public function approve(string $authorizationUrl, array $changes = []): string
    {
        $query = $this->authorizationRequest($authorizationUrl);
        $code = bin2hex(random_bytes(12));
        $this->codes[$code] = ['challenge' => $query['code_challenge'], 'redirect' => $query['redirect_uri']];
        return self::callback($query['redirect_uri'], [
            'code' => $code,
            'state' => $query['state'],
            // Discord always says who answers; GitHub does not.
            ...($this->kind === ProviderKind::Discord ? ['iss' => 'https://discord.com'] : []),
            ...$changes,
        ]);
    }

    /** The person declines at the service. */
    public function deny(string $authorizationUrl): string
    {
        $query = $this->authorizationRequest($authorizationUrl);
        return self::callback($query['redirect_uri'], ['error' => 'access_denied', 'error_description' => 'The user has denied your application access.', 'state' => $query['state']]);
    }

    /** GitHub reports errors in an answer with status 200, Discord as RFC 6749 says. */
    private function refuse(string $what): array
    {
        return match ([$this->kind, $what]) {
            [ProviderKind::GitHub, 'client'] => self::json(['error' => 'incorrect_client_credentials', 'error_description' => 'The client_id and/or client_secret passed are incorrect.']),
            [ProviderKind::GitHub, 'redirect'] => self::json(['error' => 'redirect_uri_mismatch', 'error_description' => 'The redirect_uri MUST match the registered callback URL for this application.']),
            [ProviderKind::GitHub, 'code'] => self::json(['error' => 'bad_verification_code', 'error_description' => 'The code passed is incorrect or expired.']),
            [ProviderKind::Discord, 'client'] => self::json(['error' => 'invalid_client'], 401),
            [ProviderKind::Discord, 'redirect'] => self::json(['error' => 'invalid_request', 'error_description' => 'Invalid "redirect_uri" in request.'], 400),
            [ProviderKind::Discord, 'code'] => self::json(['error' => 'invalid_grant', 'error_description' => 'Invalid "code" in request.'], 400),
        };
    }

    /**
     * @return array{state: string, code_challenge: string, redirect_uri: string}
     */
    private function authorizationRequest(string $authorizationUrl): array
    {
        Assert::assertStringStartsWith($this->kind === ProviderKind::GitHub ? 'https://github.com/login/oauth/authorize?' : 'https://discord.com/oauth2/authorize?', $authorizationUrl);
        parse_str((string) parse_url($authorizationUrl, PHP_URL_QUERY), $query);
        Assert::assertSame(
            ['code', self::CLIENT_ID, 'S256', $this->kind === ProviderKind::GitHub ? 'user:email' : 'identify email'],
            [$query['response_type'] ?? null, $query['client_id'] ?? null, $query['code_challenge_method'] ?? null, $query['scope'] ?? null],
        );
        Assert::assertArrayNotHasKey('nonce', $query, 'only an ID token would carry it back');
        foreach (['state', 'code_challenge', 'redirect_uri'] as $name) {
            Assert::assertIsString($query[$name] ?? null);
            Assert::assertNotSame('', $query[$name]);
        }
        /** @var array{state: string, code_challenge: string, redirect_uri: string} $query */
        return $query;
    }

    /**
     * @param array<string, string|null> $query
     */
    private static function callback(string $redirectUri, array $query): string
    {
        $query = array_filter($query, static fn (?string $value): bool => $value !== null);
        return parse_url($redirectUri, PHP_URL_PATH) . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array{status: int, body: string}
     */
    private static function json(array $data, int $status = 200): array
    {
        return ['status' => $status, 'body' => (string) json_encode($data)];
    }
}
