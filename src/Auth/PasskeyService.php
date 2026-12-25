<?php

declare(strict_types=1);

namespace Inferno\Auth;

use Inferno\Database\Connection;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Kernel\Config;
use Inferno\Security\WebAuthn\Base64Url;
use Inferno\Security\WebAuthn\RelyingParty;
use Inferno\Security\WebAuthn\WebAuthnException;
use Inferno\Session\Session;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\User\User;
use Inferno\User\UserRepository;
use Inferno\View\Runtime;

/**
 * Members' passkeys: adding one (after confirming the password), signing in
 * with one, and naming or removing them. Each ceremony uses a fresh random
 * challenge that lives in the session for five minutes and counts once.
 */
final readonly class PasskeyService
{
    public const int MAX_PER_MEMBER = 10;

    private const string CHALLENGE = 'webauthn_challenge';
    private const int CHALLENGE_SECONDS = 300;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Config $config,
        private Settings $settings,
        private UserRepository $users,
    ) {
    }

    public function relyingParty(): RelyingParty
    {
        return RelyingParty::fromUrl(Value::string($this->config->get('app.url')), $this->settings->string(Setting::BoardTitle));
    }

    /**
     * @return list<Passkey> newest first
     */
    public function forUser(int $userId): array
    {
        return array_map(Passkey::fromRow(...), $this->db->select('SELECT * FROM passkeys WHERE user_id = ? ORDER BY created_at DESC, id DESC', [$userId]));
    }

    /**
     * @return array<string, mixed> options for navigator.credentials.create()
     */
    public function registrationOptions(Session $session, User $user): array
    {
        if (count($this->forUser($user->id)) >= self::MAX_PER_MEMBER) {
            throw new ValidationException(['name' => Runtime::translator()->get('passkeys.too_many', ['max' => self::MAX_PER_MEMBER])]);
        }
        $challenge = $this->newChallenge($session, 'create', $user->id);
        $existing = array_map(strval(...), $this->db->column('SELECT credential_id FROM passkeys WHERE user_id = ?', [$user->id]));
        return $this->relyingParty()->creationOptions($challenge, Base64Url::decode($this->handle($user)), $user->username, $existing);
    }

    /**
     * @param array<array-key, mixed> $credential as sent by the browser
     */
    public function register(Session $session, User $user, array $credential, string $name): Passkey
    {
        $challenge = $this->takeChallenge($session, 'create', $user->id);
        $new = $this->relyingParty()->verifyRegistration($credential, $challenge);
        if ($this->db->scalar('SELECT id FROM passkeys WHERE credential_hash = ?', [self::hash($new->id)]) !== null) {
            throw new WebAuthnException('This passkey is already registered.');
        }
        $name = Str::squish(Str::clean($name, multiline: false));
        $id = $this->db->insert('passkeys', [
            'user_id' => $user->id,
            'credential_id' => $new->id,
            'credential_hash' => self::hash($new->id),
            'public_key' => $new->publicKey,
            'algorithm' => $new->algorithm,
            'sign_count' => $new->signCount,
            'name' => mb_substr($name !== '' ? $name : Runtime::translator()->get('passkeys.default_name'), 0, 100),
            'transports' => implode(' ', $new->transports),
            'backup_eligible' => $new->backupEligible,
            'backed_up' => $new->backedUp,
            'created_at' => $this->clock->timestamp(),
        ]);
        return Passkey::fromRow($this->db->first('SELECT * FROM passkeys WHERE id = ?', [$id]) ?? throw new \LogicException('Passkey vanished.'));
    }

    /**
     * @return array<string, mixed> options for navigator.credentials.get()
     */
    public function loginOptions(Session $session): array
    {
        return $this->relyingParty()->requestOptions($this->newChallenge($session, 'get', 0));
    }

    /**
     * Verifies a sign-in and returns the member the passkey belongs to.
     *
     * @param array<array-key, mixed> $credential as sent by the browser
     */
    public function authenticate(Session $session, array $credential): User
    {
        $challenge = $this->takeChallenge($session, 'get', 0);
        $credentialId = Base64Url::encode(Base64Url::decode($credential['rawId'] ?? $credential['id'] ?? null));
        $row = $this->db->first('SELECT * FROM passkeys WHERE credential_hash = ?', [self::hash($credentialId)]);
        $user = $row !== null ? $this->users->find((int) $row['user_id']) : null;
        if ($row === null || $user === null) {
            throw new WebAuthnException('Unknown passkey.');
        }
        // A discoverable credential names the account it signed for: it has to be this one.
        $handle = is_array($credential['response'] ?? null) ? ($credential['response']['userHandle'] ?? null) : null;
        if (is_string($handle) && $handle !== '' && !hash_equals($user->passkeyHandle, $handle)) {
            throw new WebAuthnException('The passkey belongs to another account.');
        }

        $data = $this->relyingParty()->verifyAssertion($credential, $challenge, (string) $row['public_key'], (int) $row['sign_count']);
        $this->db->update('passkeys', [
            'sign_count' => $data->signCount,
            'backed_up' => $data->backedUp(),
            'last_used_at' => $this->clock->timestamp(),
        ], ['id' => (int) $row['id']]);
        return $user;
    }

    public function rename(User $user, int $id, string $name): void
    {
        $name = Str::squish(Str::clean($name, multiline: false));
        if ($name === '') {
            throw new ValidationException(['name' => Runtime::translator()->get('passkeys.name_required')]);
        }
        $this->db->update('passkeys', ['name' => mb_substr($name, 0, 100)], ['id' => $id, 'user_id' => $user->id]);
    }

    public function delete(User $user, int $id): bool
    {
        return $this->db->delete('passkeys', ['id' => $id, 'user_id' => $user->id]) > 0;
    }

    private function newChallenge(Session $session, string $purpose, int $userId): string
    {
        $challenge = random_bytes(32);
        $session->set(self::CHALLENGE, [
            'purpose' => $purpose,
            'challenge' => Base64Url::encode($challenge),
            'user' => $userId,
            'at' => $this->clock->timestamp(),
        ]);
        return $challenge;
    }

    private function takeChallenge(Session $session, string $purpose, int $userId): string
    {
        $stored = $session->pull(self::CHALLENGE);
        if (!is_array($stored) || ($stored['purpose'] ?? null) !== $purpose || ($stored['user'] ?? null) !== $userId
            || $this->clock->timestamp() - Value::int($stored['at'] ?? null) > self::CHALLENGE_SECONDS) {
            throw new WebAuthnException('There is no current challenge.');
        }
        return Base64Url::decode($stored['challenge'] ?? null);
    }

    private static function hash(string $credentialId): string
    {
        return hash('sha256', $credentialId);
    }

    /** The member's random handle, created with the first passkey. */
    private function handle(User $user): string
    {
        if ($user->passkeyHandle !== '') {
            return $user->passkeyHandle;
        }
        $handle = Base64Url::encode(random_bytes(32));
        $this->users->update($user->id, ['passkey_handle' => $handle]);
        return $handle;
    }
}
