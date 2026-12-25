<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Mail\MailLog;
use Inferno\User\User;

/**
 * The first proof that someone receives mail at an account's address.
 *
 * Until then, the account may belong to someone who registered with an
 * address that is not theirs, and who set up their own ways in while
 * waiting for the real owner: a passkey, a connected sign-in service, an
 * API key, an authenticator app. When the address is proved for the first
 * time by a password reset, all of that goes, so the owner of the address
 * takes over an account nobody else can still open (account pre-hijacking).
 */
final readonly class AccountRecovery
{
    public function __construct(private Connection $db, private Clock $clock)
    {
    }

    /**
     * Marks the member's current address as confirmed. With a password reset
     * as the first proof, removes the ways in set up until then.
     *
     * A confirmation link removes nothing: it was asked for by whoever was
     * signed in, or sent at registration, so opening it does not show that
     * someone else took over. A reset does: it gives the account to whoever
     * receives the mail.
     *
     * @param bool $byReset whether a password reset link proved the address
     * @return bool whether anything was removed
     */
    public function addressProven(User $user, bool $byReset): bool
    {
        $now = $this->clock->timestamp();
        return $this->db->transaction(function (Connection $db) use ($user, $now, $byReset): bool {
            // Conditional: of two links opened at once, only one counts as the first proof.
            $first = $db->execute(
                'UPDATE users SET email_confirmed_at = ? WHERE id = ? AND email_confirmed_at = 0',
                [$now, $user->id],
            ) === 1;
            $db->execute('UPDATE users SET email_verified_at = ? WHERE id = ? AND email_verified_at = 0', [$now, $user->id]);
            MailLog::reachable($db, $user->id);
            if (!$first || !$byReset) {
                return false;
            }
            $removed = $db->delete('passkeys', ['user_id' => $user->id])
                + $db->delete('user_identities', ['user_id' => $user->id])
                + $db->execute('UPDATE api_keys SET revoked_at = ? WHERE user_id = ? AND revoked_at = 0', [$now, $user->id])
                + $db->delete('totp_recovery_codes', ['user_id' => $user->id])
                + $db->execute(
                    "UPDATE users SET totp_secret = '', totp_enabled_at = 0, totp_last_step = 0 WHERE id = ? AND totp_enabled_at > 0",
                    [$user->id],
                );
            return $removed > 0;
        });
    }
}
