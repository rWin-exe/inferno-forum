<?php

declare(strict_types=1);

namespace Inferno\Api;

use Inferno\Auth\Visitor;
use Inferno\Http\Exception\HttpException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Request;
use Inferno\Permission\Permission;
use Inferno\Security\RateLimiter;
use Inferno\User\UserState;
use Time\Duration;

/**
 * The checks every API call starts with: a usable key, an account that may
 * act, the scope the call needs, and the key's rate limit. A key the member
 * made for themselves works only while their group may make keys, so taking
 * the permission away stops the keys too.
 */
final readonly class ApiGuard
{
    /** Requests per key and window. */
    public const int RATE_LIMIT = 300;
    public const int RATE_WINDOW = 300;

    public function __construct(
        private ApiKeys $keys,
        private RateLimiter $limiter,
    ) {
    }

    /** @param ApiScope ...$orAny other scopes that will do as well */
    public function require(Request $request, Visitor $visitor, ApiScope $scope, ApiScope ...$orAny): ApiKey
    {
        $key = $request->attribute('api_key');
        if (!$key instanceof ApiKey) {
            throw new HttpException(401, '', ['WWW-Authenticate' => 'Bearer realm="api"'], phrase: 'api.unauthenticated');
        }
        $user = $visitor->user;
        if ($user === null || $user->state !== UserState::Valid || $user->isBanned) {
            throw new HttpException(403, '', phrase: 'api.account_unusable', fixedCode: 'account_unusable');
        }
        if ($key->selfService && !$visitor->can(Permission::CreateApiKeys)) {
            throw new HttpException(403, '', phrase: 'api.member_keys_off', fixedCode: 'keys_not_allowed');
        }
        $this->requireScope($key, $scope, ...$orAny);
        $wait = $this->limiter->hit('api:' . $key->id, self::RATE_LIMIT, Duration::fromSeconds(self::RATE_WINDOW));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
        $this->keys->touch($key);
        return $key;
    }

    /** For calls that only know after looking at the content what they need. */
    public function requireScope(ApiKey $key, ApiScope $scope, ApiScope ...$orAny): void
    {
        if (!array_any([$scope, ...$orAny], static fn (ApiScope $s): bool => $key->allows($s))) {
            throw new HttpException(403, '', phrase: 'api.scope_missing', phraseArgs: ['scope' => $scope->value], fixedCode: 'insufficient_scope');
        }
    }
}
