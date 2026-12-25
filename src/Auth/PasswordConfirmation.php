<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Security\RateLimiter;
use Inferno\User\PasswordHasher;
use Inferno\User\User;
use SensitiveParameter;
use Time\Duration;

use function Inferno\View\t;

/**
 * Asks for the member's current password before a change that could hand
 * the account to someone else (a new password, e-mail address or way to sign
 * in). A taken-over session alone is not enough for those changes, and it
 * cannot be used to guess the password either: after ten wrong answers in
 * fifteen minutes, the check refuses for a while.
 */
final readonly class PasswordConfirmation
{
    private const int ATTEMPTS = 10;

    public function __construct(
        private PasswordHasher $hasher,
        private RateLimiter $limiter,
    ) {
    }

    /**
     * @param array<string, mixed> $old input to show again when the check fails
     * @throws ValidationException when the password is wrong or the account has none
     * @throws TooManyRequestsException after too many wrong answers
     */
    public function confirm(User $user, #[SensitiveParameter] string $password, string $field = 'current_password', array $old = []): void
    {
        if (!$user->hasPassword()) {
            throw new ValidationException([$field => t('account.password_not_set')], $old);
        }
        $bucket = RateLimiter::bucket('password-confirm', (string) $user->id);
        // Counted before the check, so parallel guesses cannot pass it together.
        $wait = $this->limiter->consume($bucket, self::ATTEMPTS, Duration::fromMinutes(15));
        if ($wait !== null) {
            throw new TooManyRequestsException($wait, t('auth.throttled', ['seconds' => max(1, $wait->seconds)]));
        }
        if (!$this->hasher->verify($password, $user->passwordHash)) {
            throw new ValidationException([$field => t('account.current_password_wrong')], $old);
        }
        $this->limiter->refund($bucket);
    }
}
