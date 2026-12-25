<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Kernel\Clock;
use Inferno\Session\Session;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Value;

/**
 * Whether the member at this browser proved recently that they are who the
 * session says: by signing in, or on the confirmation page with their
 * password, an authenticator code, a passkey or an e-mail link.
 *
 * The Admin control panel and changes to how an account is reached (e-mail,
 * name, two-step verification, passkeys, API keys, sign-in providers, data
 * export and deletion) need it, so that a session someone else got hold of,
 * or a browser left signed in, does not open them. It lasts the number of
 * minutes the board sets (Confirm again after) and is extended by each such
 * request, so working through the Admin control panel does not ask again.
 * It ends with the session; resuming from a "remember me" cookie does not
 * count as confirming.
 */
final readonly class RecentConfirmation
{
    private const string AT = 'confirmed_at';
    private const string USER = 'confirmed_user';

    public function __construct(
        private Clock $clock,
        private Settings $settings,
    ) {
    }

    public function isFresh(Session $session, int $userId): bool
    {
        if ($userId <= 0 || Value::int($session->get(self::USER)) !== $userId) {
            return false;
        }
        return Value::int($session->get(self::AT)) >= $this->clock->timestamp() - 60 * $this->settings->int(Setting::ConfirmationMinutes);
    }

    /** The member just proved who they are. */
    public function confirmed(Session $session, int $userId): void
    {
        $session->set(self::USER, $userId);
        $session->set(self::AT, $this->clock->timestamp());
    }

    /** Another protected request: the window starts again from now. */
    public function extend(Session $session, int $userId): void
    {
        if ($this->isFresh($session, $userId)) {
            $session->set(self::AT, $this->clock->timestamp());
        }
    }

    public function forget(Session $session): void
    {
        $session->remove(self::AT);
        $session->remove(self::USER);
    }
}
