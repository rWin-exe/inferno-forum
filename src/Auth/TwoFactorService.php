<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Database\Connection;
use Inferno\Kernel\Clock;
use Inferno\Security\Keyring;
use Inferno\Support\Token;
use Inferno\User\User;
use SensitiveParameter;

/**
 * TOTP enrolment and verification. Secrets are stored encrypted with a key
 * derived from the installation secret; recovery codes are stored hashed.
 */
final readonly class TwoFactorService
{
    public function __construct(
        private Connection $db,
        private Keyring $keyring,
        private Clock $clock,
        private Totp $totp = new Totp(),
    ) {
    }

    public function newSecret(): string
    {
        return Totp::generateSecret();
    }

    public function provisioningUri(string $secret, User $user, string $issuer): string
    {
        return $this->totp->provisioningUri($secret, $user->username, $issuer);
    }

    /**
     * Confirms a pending secret with a code and enables two-step login.
     *
     * @return list<string>|null recovery codes on success
     */
    public function enable(User $user, #[SensitiveParameter] string $secret, string $code): ?array
    {
        $step = $this->totp->verify($secret, $code, $this->clock->timestamp());
        if ($step === null) {
            return null;
        }
        $codes = [];
        $this->db->transaction(function (Connection $db) use ($user, $secret, $step, &$codes): void {
            $db->update('users', [
                'totp_secret' => $this->keyring->encrypt('totp', $secret),
                'totp_enabled_at' => $this->clock->timestamp(),
                'totp_last_step' => $step,
            ], ['id' => $user->id]);
            $codes = $this->regenerateRecoveryCodes($user->id);
        });
        return $codes;
    }

    public function disable(User $user): void
    {
        $this->db->transaction(function (Connection $db) use ($user): void {
            $db->update('users', ['totp_secret' => '', 'totp_enabled_at' => 0, 'totp_last_step' => 0], ['id' => $user->id]);
            $db->delete('totp_recovery_codes', ['user_id' => $user->id]);
        });
    }

    /** Whether a code is one from an authenticator app (six digits), not a recovery code. */
    public static function isAppCode(string $code): bool
    {
        return preg_match('/^\d{6}$/', preg_replace('/\s+/', '', trim($code)) ?? '') === 1;
    }

    /**
     * Whether the member's authenticator codes can be checked at all: the
     * stored secret no longer opens after the board's secret key changed.
     * Recovery codes still work then.
     */
    public function appCodesCheckable(User $user): bool
    {
        return $this->keyring->decrypt('totp', $user->totpSecret) !== null;
    }

    /**
     * Verifies a TOTP code (with replay protection) or a recovery code.
     */
    public function verify(User $user, string $code): bool
    {
        $code = trim($code);
        if (self::isAppCode($code)) {
            $secret = $this->keyring->decrypt('totp', $user->totpSecret);
            if ($secret === null) {
                return false;
            }
            $lastStep = (int) $this->db->scalar('SELECT totp_last_step FROM users WHERE id = ?', [$user->id]);
            $step = $this->totp->verify($secret, $code, $this->clock->timestamp(), $lastStep);
            if ($step === null) {
                return false;
            }
            // Conditional update closes the race between two concurrent uses of the same code.
            return $this->db->execute('UPDATE users SET totp_last_step = ? WHERE id = ? AND totp_last_step < ?', [$step, $user->id, $step]) === 1;
        }

        $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $code) ?? '');
        if (strlen($normalized) !== 10) {
            return false;
        }
        return $this->db->execute(
            'UPDATE totp_recovery_codes SET used_at = ? WHERE user_id = ? AND code_hash = ? AND used_at = 0',
            [$this->clock->timestamp(), $user->id, Token::hash($normalized)],
        ) === 1;
    }

    /**
     * @return list<string> fresh recovery codes (shown once)
     */
    public function regenerateRecoveryCodes(int $userId): array
    {
        $codes = [];
        $rows = [];
        for ($i = 0; $i < 10; $i++) {
            $code = strtolower(substr(Totp::base32Encode(random_bytes(8)), 0, 10));
            $codes[] = substr($code, 0, 5) . '-' . substr($code, 5);
            $rows[] = ['user_id' => $userId, 'code_hash' => Token::hash($code), 'used_at' => 0];
        }
        $this->db->delete('totp_recovery_codes', ['user_id' => $userId]);
        $this->db->insertMany('totp_recovery_codes', $rows);
        return $codes;
    }

    public function remainingRecoveryCodes(int $userId): int
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM totp_recovery_codes WHERE user_id = ? AND used_at = 0', [$userId]);
    }
}
