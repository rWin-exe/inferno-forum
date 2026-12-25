<?php

declare(strict_types=1);

namespace Inferno\Http\Controller;

use Inferno\Api\ApiKey;
use Inferno\Api\ApiKeys;
use Inferno\Api\ApiScope;
use Inferno\Auth\Visitor;
use Inferno\Http\Controller;
use Inferno\Http\Exception\ForbiddenException;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Middleware\RequireMember;
use Inferno\Http\Middleware\RequireRecentConfirmation;
use Inferno\Http\Request;
use Inferno\Http\Response;
use Inferno\I18n\LocaleNegotiator;
use Inferno\Kernel\Clock;
use Inferno\Permission\Permission;
use Inferno\Permission\StaffRights;
use Inferno\Queue\Handlers\SendMail;
use Inferno\Queue\JobQueue;
use Inferno\Routing\Attribute\Get;
use Inferno\Routing\Attribute\Post;
use Inferno\Routing\Attribute\RouteGroup;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\User\User;
use Inferno\Validation\Field;
use Time\Duration;

use function Inferno\View\absolute_route;

/**
 * API keys members make for themselves, where their group may. A key acts
 * as the member, so making one asks for the password, the member hears of
 * it by e-mail, and it works only while the group keeps the permission.
 * The page also lists keys administrators made for the account; the member
 * can revoke any of them.
 */
#[RouteGroup(prefix: '/account/api-keys', name: 'account.api-keys', middleware: [RequireMember::class, RequireRecentConfirmation::class])]
final class AccountApiKeyController extends Controller
{
    /** Keys a member can have working at once. */
    public const int MAX_KEYS = 10;

    /** How long a key can last, in days; 0 until it is revoked. */
    public const array EXPIRY_DAYS = ['30', '90', '365', '0'];

    private const int CREATED_PER_HOUR = 10;

    public function __construct(
        private readonly ApiKeys $keys,
        private readonly RateLimiter $limiter,
        private readonly Clock $clock,
        private readonly JobQueue $queue,
        private readonly Settings $settings,
        private readonly LocaleNegotiator $locales,
    ) {
    }

    #[Get('', name: '')]
    public function index(Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        $keys = $this->keys->forMember($user->id);
        // Keys stay visible, to be revoked, after the group lost the permission.
        if ($keys === [] && !$visitor->can(Permission::CreateApiKeys)) {
            throw new ForbiddenException($this->t('api.member_not_allowed'));
        }
        return $this->page($visitor, $user, $keys, null);
    }

    #[Post('', name: '.create')]
    public function create(Request $request, Visitor $visitor): Response
    {
        $user = $visitor->requireMember();
        if (!$visitor->can(Permission::CreateApiKeys)) {
            throw new ForbiddenException($this->t('api.member_not_allowed'));
        }
        $input = $this->validate($request, [
            'name' => Field::text()->required()->max(100),
            'expires_days' => Field::choice(self::EXPIRY_DAYS)->default('90'),
        ]);
        $old = ['name' => $input->string('name'), 'expires_days' => $input->string('expires_days')];
        $scopes = self::scopes($visitor, $request->body['scopes'] ?? null);
        if ($scopes === []) {
            throw new ValidationException(['scopes' => $this->t('api.admin_scopes_required')], $old);
        }
        if ($this->keys->activeCount($user->id, selfServiceOnly: true) >= self::MAX_KEYS) {
            throw new ValidationException(['name' => $this->t('api.member_too_many', ['max' => self::MAX_KEYS])], $old);
        }
        $wait = $this->limiter->hit(RateLimiter::bucket('api-key-create', (string) $user->id), self::CREATED_PER_HOUR, Duration::fromHours(1));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }

        $days = (int) $input->string('expires_days');
        $now = $this->clock->timestamp();
        [$key] = $this->keys->create($input->string('name'), $user->id, $scopes, $days > 0 ? $now + $days * 86_400 : 0, $user->id, selfService: true);
        $this->tellMember($user, $request, $input->string('name'), $scopes, $now);
        // Shown once, on this page; only its hash is stored.
        return $this->page($visitor, $user, $this->keys->forMember($user->id), $key);
    }

    #[Post('/{id:int}/revoke', name: '.revoke')]
    public function revoke(Visitor $visitor, int $id): Response
    {
        $user = $visitor->requireMember();
        if (!$this->keys->revokeFor($user->id, $id)) {
            $this->notFound();
        }
        $this->flash($this->t('api.admin_revoked'));
        return $this->redirectTo('account.api-keys');
    }

    /**
     * @param list<ApiKey> $keys
     */
    private function page(Visitor $visitor, User $user, array $keys, ?string $newKey): Response
    {
        $now = $this->clock->timestamp();
        return $this->render('account/api-keys', [
            'user' => $user,
            'section' => 'api-keys',
            'keys' => $keys,
            'newKey' => $newKey,
            'scopes' => self::offered($visitor),
            'expiryDays' => self::EXPIRY_DAYS,
            'canCreate' => $visitor->can(Permission::CreateApiKeys),
            'atLimit' => count(array_filter($keys, static fn (ApiKey $k): bool => $k->selfService && !$k->hasExpired($now))) >= self::MAX_KEYS,
            'maxKeys' => self::MAX_KEYS,
            'now' => $now,
        ]);
    }

    /**
     * The scopes a member can give a key of their own: moderating only where
     * they have something to moderate with.
     *
     * @return list<ApiScope>
     */
    private static function offered(Visitor $visitor): array
    {
        return StaffRights::heldIn($visitor->permissions) ? [ApiScope::Read, ApiScope::Write, ApiScope::Moderate] : [ApiScope::Read, ApiScope::Write];
    }

    /**
     * The scopes asked for; the others need reading, so they bring it along.
     *
     * @return list<ApiScope>
     */
    private static function scopes(Visitor $visitor, mixed $values): array
    {
        $chosen = [];
        foreach (is_array($values) ? $values : [] as $value) {
            $scope = is_string($value) ? ApiScope::tryFrom($value) : null;
            if ($scope !== null) {
                $chosen[$scope->value] = $scope;
            }
        }
        if ($chosen !== []) {
            $chosen[ApiScope::Read->value] = ApiScope::Read;
        }
        return array_values(array_filter(self::offered($visitor), static fn (ApiScope $s): bool => isset($chosen[$s->value])));
    }

    /**
     * A new way to act as the member: they hear of it, in case it was not them.
     *
     * @param list<ApiScope> $scopes
     */
    private function tellMember(User $user, Request $request, string $name, array $scopes, int $at): void
    {
        if (!$user->hasConfirmedEmail) {
            return;
        }
        $board = $this->settings->string(Setting::BoardTitle);
        SendMail::queue(
            $this->queue,
            $user->email,
            $user->username,
            $this->locales->forMember($user->locale),
            'emails.api_key_created_subject',
            ['board' => $board],
            'api_key_created',
            [
                'name' => $user->username,
                'board_name' => $board,
                'key_name' => $name,
                'scopes' => array_map(static fn (ApiScope $s): string => $s->value, $scopes),
                'user_agent' => mb_substr($request->userAgent(), 0, 255),
                'ip' => $request->ip(),
                'at' => $at,
                'keys_url' => absolute_route('account.api-keys'),
            ],
            timezone: $user->timezone,
        );
    }
}
