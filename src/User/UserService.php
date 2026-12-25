<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Cache\GuestPageVersion;
use Inferno\Database\Connection;
use Inferno\Database\UniqueConstraintViolation;
use Inferno\Http\Exception\ValidationException;
use Inferno\Kernel\Clock;
use Inferno\Queue\Handlers\RefreshNameCopies;
use Inferno\Queue\JobQueue;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\View\Runtime;
use SensitiveParameter;

/**
 * Creating accounts and changing their identity attributes, with all
 * validation in one place (registration, installer, Admin CP).
 */
final readonly class UserService
{
    public function __construct(
        private Connection $db,
        private UserRepository $users,
        private UsernamePolicy $usernames,
        private PasswordPolicy $passwords,
        private PasswordHasher $hasher,
        private Settings $settings,
        private Clock $clock,
        private UsernameHistory $history,
        private JobQueue $queue,
        private GuestPageVersion $guestPages,
        private GroupMentions $groupMentions,
    ) {
    }

    /**
     * @param string|null $password null for an account that signs in through a provider only
     * @param list<int> $secondaryGroups
     * @param string|null $timezone the time zone their browser named; without one, the board's until it does
     * @param bool $choseLanguage whether they picked the language they sign up in, instead of getting their browser's
     * @throws ValidationException
     */
    public function create(
        string $username,
        string $email,
        #[SensitiveParameter] ?string $password,
        int $primaryGroupId = SystemGroup::Registered->value,
        UserState $state = UserState::Valid,
        array $secondaryGroups = [],
        bool $enforceReserved = true,
        ?string $timezone = null,
        bool $choseLanguage = false,
    ): User {
        $username = $this->usernames->normalize($username);
        $email = mb_strtolower(trim($email));
        $errors = [];

        $error = $this->validateUsername($username, $enforceReserved);
        if ($error !== null) {
            $errors['username'] = $error;
        }
        if ($this->users->emailTaken($email)) {
            $errors['email'] = Runtime::translator()->get('auth.email_taken');
        }
        $passwordError = $password !== null ? $this->passwords->check($password, $username) : null;
        if ($passwordError !== null) {
            $errors['password'] = Runtime::translator()->get($passwordError, ['min' => $this->passwords->minLength]);
        }
        if ($errors !== []) {
            throw new ValidationException($errors, ['username' => $username, 'email' => $email]);
        }

        $now = $this->clock->timestamp();
        try {
            $id = $this->db->transaction(function (Connection $db) use ($username, $email, $password, $primaryGroupId, $state, $now, $timezone, $choseLanguage): int {
                return $db->insert('users', [
                    'username' => $username,
                    'username_key' => $this->usernames->key($username),
                    'username_skeleton' => $this->usernames->skeleton($username),
                    'email' => $email,
                    'password_hash' => $password !== null ? $this->hasher->hash($password) : '',
                    'primary_group_id' => $primaryGroupId,
                    'state' => $state->value,
                    'created_at' => $now,
                    'last_activity_at' => $now,
                    'email_verified_at' => $state === UserState::EmailPending ? 0 : $now,
                    'theme' => 'auto',
                    // The language they signed up in stays if they chose it; else it follows their browser, where guests' does.
                    'locale' => Runtime::translator()->locale(),
                    'locale_auto' => !$choseLanguage && $this->settings->bool(Setting::DetectBrowserLanguage),
                    'timezone' => $timezone ?? $this->settings->string(Setting::DefaultTimezone),
                    'timezone_auto' => true,
                ]);
            });
        } catch (UniqueConstraintViolation) {
            // Lost a race against a concurrent registration with the same name/e-mail.
            throw new ValidationException(['username' => Runtime::translator()->get('auth.username_taken')], ['username' => $username, 'email' => $email]);
        }

        $this->users->setGroups($id, $primaryGroupId, $secondaryGroups);
        return $this->users->find($id) ?? throw new \LogicException('User vanished after creation.');
    }

    public function validateUsername(string $username, bool $enforceReserved = true, int $exceptUserId = 0): ?string
    {
        $error = $this->usernames->validate(
            $username,
            $this->settings->int(Setting::UsernameMinLength),
            $this->settings->int(Setting::UsernameMaxLength),
            $enforceReserved ? $this->settings->lines(Setting::ReservedUsernames) : [],
        );
        if ($error !== null) {
            return Runtime::translator()->get($error);
        }
        // A group's name for mentions is taken as well: "@name" must reach one or the other.
        if ($this->users->skeletonTaken($username, $exceptUserId) || $this->groupMentions->usernameClashes($username)) {
            return Runtime::translator()->get('auth.username_taken');
        }
        // A name someone gave up stays theirs for a while, so nobody can pass for them under it.
        if ($enforceReserved && $this->history->heldForAnother($username, $exceptUserId)) {
            return Runtime::translator()->get('auth.username_recently_used');
        }
        return null;
    }

    /**
     * A user name to offer someone who is known by these names elsewhere, the best first: the
     * first one they could have here. When none is free, the best one, for them to change.
     *
     * @param list<string> $names
     */
    public function suggestUsername(array $names): string
    {
        $names = array_map($this->usernames->tidy(...), $names);
        return array_find($names, fn (string $name): bool => $this->validateUsername($name) === null) ?? $names[0] ?? '';
    }

    public function changePassword(User $user, #[SensitiveParameter] string $password): void
    {
        $error = $this->passwords->check($password, $user->username);
        if ($error !== null) {
            throw new ValidationException(['password' => Runtime::translator()->get($error, ['min' => $this->passwords->minLength])]);
        }
        $this->users->update($user->id, ['password_hash' => $this->hasher->hash($password)]);
    }

    /**
     * Gives a member a new name. The change is recorded (see
     * UsernameHistory), and the copies of the name kept with content follow
     * in the background (see NameCopies).
     *
     * @param int $changedBy who made the change: the member, or someone of the team
     * @param bool $byMember whether the member chose the name: the reserved names, and names
     *                       others gave up recently, are then off limits
     * @throws ValidationException
     */
    public function rename(User $user, string $username, int $changedBy, bool $byMember = false): void
    {
        $username = $this->usernames->normalize($username);
        if ($username === $user->username) {
            return;
        }
        $error = $this->validateUsername($username, $byMember, $user->id);
        if ($error !== null) {
            throw new ValidationException(['username' => $error], ['username' => $username]);
        }
        try {
            $this->db->transaction(function (Connection $db) use ($user, $username, $changedBy): void {
                $db->update('users', [
                    'username' => $username,
                    'username_key' => $this->usernames->key($username),
                    'username_skeleton' => $this->usernames->skeleton($username),
                ], ['id' => $user->id]);
                $db->insert('username_changes', [
                    'user_id' => $user->id,
                    'old_name' => $user->username,
                    'old_key' => $this->usernames->key($user->username),
                    'old_skeleton' => $this->usernames->skeleton($user->username),
                    'new_name' => $username,
                    'changed_by_user_id' => $changedBy,
                    'created_at' => $this->clock->timestamp(),
                ]);
            });
        } catch (UniqueConstraintViolation) {
            // Lost a race against someone taking the same name.
            throw new ValidationException(['username' => Runtime::translator()->get('auth.username_taken')], ['username' => $username]);
        }
        RefreshNameCopies::queue($this->queue, $user->id);
        $this->guestPages->invalidate();
    }
}
