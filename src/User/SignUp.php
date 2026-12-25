<?php

declare(strict_types=1);

namespace Inferno\User;

use Closure;
use Inferno\Auth\EmailConfirmation;
use Inferno\Auth\Visitor;
use Inferno\Database\Connection;
use Inferno\EarlyPost\EarlyOutcome;
use Inferno\Http\Exception\TooManyRequestsException;
use Inferno\Http\Exception\ValidationException;
use Inferno\Http\Request;
use Inferno\Invitation\Invitations;
use Inferno\Invitation\OpenedInvitation;
use Inferno\Kernel\Clock;
use Inferno\Legal\LegalService;
use Inferno\Moderation\RegistrationBlocks;
use Inferno\Moderation\RegistrationQueue;
use Inferno\Moderation\StaffAlerts;
use Inferno\Security\ContentFilter;
use Inferno\Security\IpAddress;
use Inferno\Security\RateLimiter;
use Inferno\Settings\Setting;
use Inferno\Settings\Settings;
use Inferno\Support\TimeZones;
use Inferno\View\Runtime;
use SensitiveParameter;
use Time\Duration;

/**
 * Making one's own account, with a password or through a sign-in provider:
 * who may, which state the account starts in, and what follows when it is
 * made and when its address is confirmed.
 *
 * An account goes through up to two steps before it is active: the address
 * is confirmed, then the team approves it. Either can be switched off, a
 * provider that vouches for the address spares the first, and some
 * invitations spare the second.
 */
final readonly class SignUp
{
    /** Where the invitation someone opened is kept in the session until they register. */
    public const string INVITATION = 'invitation';

    /** Accounts made from one network within an hour, by themselves or with an invitation (a class, a club). */
    private const int PER_HOUR = 5;
    private const int PER_HOUR_INVITED = 40;

    public function __construct(
        private Connection $db,
        private Clock $clock,
        private Settings $settings,
        private UserService $accounts,
        private UserRepository $users,
        private Invitations $invitations,
        private RegistrationBlocks $blocks,
        private RegistrationQueue $registrations,
        private RateLimiter $limiter,
        private ContentFilter $filter,
        private LegalService $legal,
        private EmailConfirmation $confirmation,
        private JoinNotifier $joins,
        private StaffAlerts $staffAlerts,
    ) {
    }

    /** The invitation the visitor opened in this browser, whether it still works or not. */
    public function invitation(Visitor $visitor): ?OpenedInvitation
    {
        $code = $visitor->session->get(self::INVITATION);
        return is_string($code) ? $this->invitations->open($code) : null;
    }

    /** Whether new members are let in at the moment, with this invitation or without one. */
    public function isOpenTo(?OpenedInvitation $invitation): bool
    {
        return match (RegistrationMode::of($this->settings)) {
            RegistrationMode::Open => true,
            RegistrationMode::Invite => $invitation?->isUsable() === true,
            RegistrationMode::Closed => false,
        };
    }

    /** Why the visitor cannot make an account, or null. */
    public function refusal(Visitor $visitor, ?OpenedInvitation $invitation): ?string
    {
        $phrase = match (true) {
            !$this->isOpenTo($invitation) => RegistrationMode::of($this->settings) === RegistrationMode::Closed ? 'auth.registration_closed' : 'auth.registration_invite_only',
            $this->blocks->blocks($visitor->ip) => 'auth.registration_blocked',
            default => null,
        };
        return $phrase === null ? null : Runtime::translator()->get($phrase);
    }

    /** How long a note to the team can be, 0 when nobody decides about this account. */
    public function noteLength(?OpenedInvitation $invitation): int
    {
        return $this->needsApproval($invitation) ? RegistrationQueue::NOTE_MAX : 0;
    }

    /** Whether the team decides about other new accounts, but not about one made with this invitation. */
    public function sparesApproval(?OpenedInvitation $invitation): bool
    {
        return $this->settings->bool(Setting::ApproveRegistrations) && !$this->needsApproval($invitation);
    }

    /**
     * What a new account waits for before it can take part, if anything.
     *
     * @param bool $emailProven whether the address is known to be the person's own
     */
    public function firstState(?OpenedInvitation $invitation, bool $emailProven = false): UserState
    {
        return match (true) {
            !$emailProven && $this->settings->bool(Setting::EmailVerification) => UserState::EmailPending,
            $this->needsApproval($invitation) => UserState::Moderated,
            default => UserState::Valid,
        };
    }

    /**
     * @throws TooManyRequestsException when many accounts were made from the visitor's network
     */
    public function throttle(Visitor $visitor, ?OpenedInvitation $invitation): void
    {
        $invited = $invitation?->isUsable() === true;
        $wait = $this->limiter->hit(
            RateLimiter::bucket($invited ? 'register-invited' : 'register', IpAddress::subnet($visitor->ip)),
            $invited ? self::PER_HOUR_INVITED : self::PER_HOUR,
            Duration::fromHours(1),
        );
        if ($wait !== null) {
            throw new TooManyRequestsException($wait);
        }
    }

    /**
     * The checks that follow the form's own: the address may be used here, and
     * the board's documents were accepted as they are now.
     *
     * @throws ValidationException
     */
    public function assertAcceptable(Request $request, string $email): void
    {
        $translator = Runtime::translator();
        if ($this->filter->isEmailBlocked($email)) {
            throw new ValidationException(['email' => $translator->get('auth.email_domain_blocked')]);
        }
        if ($this->legal->current() === []) {
            return;
        }
        if (!$request->bool('accept_legal')) {
            throw new ValidationException(['accept_legal' => $translator->get('legal.accept_required')]);
        }
        if (!$this->legal->shownAreCurrent($request->input('legal_version'))) {
            throw new ValidationException(['accept_legal' => $translator->get('legal.changed_meanwhile')]);
        }
    }

    /**
     * Makes the account and sets off what comes next: the confirmation
     * e-mail, the team's approval, or the welcome.
     *
     * @param string|null $password null for an account that signs in through a provider
     * @param bool $emailProven whether the address is known to be the person's own
     * @param string $source where the documents were accepted
     * @param (Closure(User): void)|null $alongside work that belongs to making the account, done in the same transaction
     * @throws ValidationException
     */
    public function create(
        Visitor $visitor,
        string $username,
        string $email,
        #[SensitiveParameter] ?string $password,
        string $note,
        ?OpenedInvitation $invitation,
        bool $emailProven = false,
        string $source = 'registration',
        ?Closure $alongside = null,
        string $timezone = '',
    ): User {
        $used = $invitation?->isUsable() === true ? $invitation->invitation : null;
        $approval = $this->needsApproval($invitation);
        $state = $this->firstState($invitation, $emailProven);
        $zone = TimeZones::known($timezone);
        $choseLanguage = $visitor->session->has('locale');
        $id = $this->db->transaction(function (Connection $db) use ($username, $email, $password, $state, $used, $emailProven, $alongside, $zone, $choseLanguage): int {
            $user = $this->accounts->create($username, $email, $password, state: $state, timezone: $zone, choseLanguage: $choseLanguage);
            if ($used !== null && !$this->invitations->redeem($used, $user)) {
                // Its last place went to someone else, or it was withdrawn, since the form was sent.
                throw new ValidationException(['username' => Runtime::translator()->get('invitations.just_ended')]);
            }
            if ($emailProven) {
                $db->update('users', ['email_confirmed_at' => $this->clock->timestamp()], ['id' => $user->id]);
            }
            if ($alongside !== null) {
                $alongside($user);
            }
            return $user->id;
        });
        $user = $this->users->find($id) ?? throw new \LogicException('User vanished after signing up.');
        $visitor->session->remove(self::INVITATION);

        if ($this->legal->current() !== []) {
            $this->legal->accept($user, $source);
        }
        // Kept also while the address waits to be confirmed: approval comes after that.
        if ($approval) {
            $this->registrations->request($user, $note, $visitor->ip);
        }
        if ($state === UserState::EmailPending) {
            $this->confirmation->send($user);
        } else {
            $this->arrived($user, $state);
        }
        return $user;
    }

    /**
     * The member just proved they receive mail at their address. An account
     * that waited for that moves on to the team's approval or becomes active.
     *
     * @return EarlyOutcome what became of the texts that waited with the account
     */
    public function addressProven(User $user): EarlyOutcome
    {
        if ($user->state !== UserState::EmailPending) {
            return new EarlyOutcome();
        }
        $next = $this->settings->bool(Setting::ApproveRegistrations) && !$this->invitations->skipsApproval($user->id) ? UserState::Moderated : UserState::Valid;
        // Conditional: of two links opened at once, only one moves the account on.
        $changed = $this->db->execute(
            'UPDATE users SET state = ? WHERE id = ? AND state = ?',
            [$next->value, $user->id, UserState::EmailPending->value],
        );
        if ($changed === 0) {
            return new EarlyOutcome();
        }
        if ($next === UserState::Valid) {
            // The team need not decide any more, if it had to when the account was made.
            $this->db->delete('registration_requests', ['user_id' => $user->id]);
        }
        return $this->arrived($user, $next);
    }

    /** What the new member reads on the next page. */
    public function welcome(User $user): string
    {
        return match ($user->state) {
            UserState::EmailPending => Runtime::translator()->get('auth.registered_verify', ['email' => $user->email]),
            UserState::Moderated => Runtime::translator()->get('auth.registered_moderated'),
            default => Runtime::translator()->get('auth.registered', ['name' => $user->username]),
        };
    }

    /** Whether the team decides about an account made with this invitation, or without one. */
    public function needsApproval(?OpenedInvitation $invitation): bool
    {
        return $this->settings->bool(Setting::ApproveRegistrations)
            && !($invitation?->isUsable() === true && $invitation->invitation->skipsApproval);
    }

    private function arrived(User $user, UserState $state): EarlyOutcome
    {
        if ($state === UserState::Valid) {
            return $this->joins->joined($user);
        }
        if ($state === UserState::Moderated) {
            $this->staffAlerts->registrationWaiting($user);
        }
        return new EarlyOutcome();
    }
}
