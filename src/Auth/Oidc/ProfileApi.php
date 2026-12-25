<?php

declare(strict_types=1);

namespace Inferno\Auth\Oidc;

use LogicException;
use SensitiveParameter;

/**
 * Who signed in at GitHub or Discord, which hand out access tokens but no
 * documented ID tokens: the board asks the service's own API with the token
 * it just received for the code. The token serves for these requests only
 * and is then dropped.
 *
 * People are recognised by the number of their account. Names are no use for
 * that: both services let people change them, and give a name that became
 * free to someone else.
 */
final readonly class ProfileApi
{
    private const string GITHUB = 'https://api.github.com';
    private const array GITHUB_HEADERS = ['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2026-03-10'];
    /** Stand-ins GitHub hands out for people who keep their address private; mail to them goes nowhere. */
    private const string GITHUB_STAND_IN = '@users.noreply.github.com';
    private const string DISCORD = 'https://discord.com/api/v10';

    public function __construct(private OidcHttp $http)
    {
    }

    /**
     * @throws OidcException
     */
    public function read(ProviderKind $kind, #[SensitiveParameter] string $token): Profile
    {
        // It becomes part of a header.
        if (preg_match('/^[\x21-\x7e]{1,4096}$/D', $token) !== 1) {
            throw new OidcException('The provider sent no usable access token.');
        }
        $headers = ['Authorization' => 'Bearer ' . $token, ...$kind->headers()];
        return match ($kind) {
            ProviderKind::GitHub => $this->gitHub([...$headers, ...self::GITHUB_HEADERS]),
            ProviderKind::Discord => $this->discord($headers),
            ProviderKind::OpenId => throw new LogicException('OpenID Connect providers say who signed in with an ID token.'),
        };
    }

    /**
     * @param array<string, string> $headers
     */
    private function gitHub(#[SensitiveParameter] array $headers): Profile
    {
        $user = $this->object(self::GITHUB . '/user', $headers);
        $id = $user['id'] ?? null;
        if (!is_int($id) || $id < 1) {
            throw new OidcException('GitHub did not say who signed in.');
        }
        [$email, $verified] = $this->gitHubAddress($headers);
        return Profile::of((string) $id, $email, $verified, [$user['login'] ?? null, $user['name'] ?? null]);
    }

    /**
     * The person's main address if they confirmed it at GitHub, else another they confirmed, else
     * the main one as it is. Signing in does not depend on it: whoever has no account here yet can
     * enter an address.
     *
     * @param array<string, string> $headers
     * @return array{string, bool} the address and whether GitHub vouches for it
     */
    private function gitHubAddress(#[SensitiveParameter] array $headers): array
    {
        try {
            $response = $this->http->get(self::GITHUB . '/user/emails?per_page=100', $headers);
        } catch (OidcException) {
            return ['', false];
        }
        $list = $response['status'] === 200 ? json_decode($response['body'], true, 8) : null;
        $best = ['', false];
        $rank = 0;
        foreach (is_array($list) ? $list : [] as $entry) {
            $email = is_array($entry) ? $entry['email'] ?? null : null;
            if (!is_array($entry) || !is_string($email) || str_ends_with(strtolower($email), self::GITHUB_STAND_IN)) {
                continue;
            }
            $primary = ($entry['primary'] ?? null) === true;
            $verified = ($entry['verified'] ?? null) === true;
            $value = ($verified ? 2 : 0) + ($primary ? 1 : 0);
            if ($value > $rank) {
                $rank = $value;
                $best = [$email, $verified];
            }
        }
        return $best;
    }

    /**
     * @param array<string, string> $headers
     */
    private function discord(#[SensitiveParameter] array $headers): Profile
    {
        $user = $this->object(self::DISCORD . '/users/@me', $headers);
        $id = $user['id'] ?? null;
        if (!is_string($id) || !ProviderKind::Discord->isSubject($id)) {
            throw new OidcException('Discord did not say who signed in.');
        }
        return Profile::of($id, $user['email'] ?? null, ($user['verified'] ?? null) === true, [$user['global_name'] ?? null, $user['username'] ?? null]);
    }

    /**
     * @param array<string, string> $headers
     * @return array<array-key, mixed>
     */
    private function object(string $url, #[SensitiveParameter] array $headers): array
    {
        $response = $this->http->get($url, $headers);
        $document = json_decode($response['body'], true, 16);
        if ($response['status'] !== 200 || !is_array($document)) {
            throw new OidcException("The provider did not say who signed in (HTTP {$response['status']}).");
        }
        return $document;
    }
}
