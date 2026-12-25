<?php

declare(strict_types=1);

namespace Inferno\User;

use Inferno\Legal\LegalKind;
use Inferno\Mail\BounceReason;
use Inferno\Permission\PermissionSet;

use function Inferno\View\member_title;

/**
 * Snapshot of a member account. Immutable: changes go through services that
 * write the database and reload the member.
 */
final class User implements Identity
{
    /**
     * @param list<int> $groupIds primary + secondary groups
     */
    public function __construct(
        public readonly int $id,
        public readonly string $username,
        public readonly string $email,
        public readonly string $passwordHash,
        public readonly int $primaryGroupId,
        public readonly array $groupIds,
        public readonly UserState $state,
        public readonly bool $isBanned,
        public readonly bool $isStaff,
        public readonly string $customTitle,
        public readonly int $avatarVersion,
        public readonly string $about,
        public readonly string $signature,
        public readonly string $signatureHtml,
        public readonly string $location,
        public readonly string $website,
        public readonly string $timezone,
        public readonly string $locale,
        public readonly string $theme,
        public readonly int $createdAt,
        public readonly int $lastActivityAt,
        public readonly int $lastPostAt,
        public readonly int $forumReadAt,
        public readonly int $messageCount,
        public readonly int $threadCount,
        public readonly int $reactionScore,
        public readonly int $alertsUnread,
        /** Counted live from participant flags; only loaded with the visitor (findWithPermissions). */
        public readonly int $conversationsUnread,
        public readonly int $emailVerifiedAt,
        public readonly string $totpSecret,
        public readonly int $totpEnabledAt,
        public readonly bool $showOnline,
        public readonly bool $autoWatch,
        public readonly bool $emailOnWatch,
        public readonly bool $allowConversations,
        public readonly int $permissionCombinationId,
        public readonly string $styleClass = '',
        public readonly string $groupTitle = '',
        public readonly ?PermissionSet $permissions = null,
        public readonly int $solutionCount = 0,
        public readonly int $warningPoints = 0,
        /** When the member asked for the account to be deleted (0: not requested). */
        public readonly int $deletionRequestedAt = 0,
        /** Versions of the terms and the privacy policy the member accepted. */
        public readonly int $termsVersion = 0,
        public readonly int $privacyVersion = 0,
        /** Random id that passkeys carry instead of anything identifying (base64url, '' until the first passkey). */
        public readonly string $passkeyHandle = '',
        /** @var list<string> alert types the member turned off */
        public readonly array $alertsOff = [],
        /** How e-mails about watched content arrive: instant, daily, weekly or never. */
        public readonly string $emailFrequency = 'instant',
        public readonly int $digestSentAt = 0,
        /** Whether they want an e-mail about what they missed when they have been away. */
        public readonly bool $missedEmail = false,
        public readonly int $trophyPoints = 0,
        /** Whether the member gets an e-mail when their account signs in from a browser it was not used with before. */
        public readonly bool $signInAlerts = true,
        /** @var list<string> the staff e-mails the member asked for: report, approval, registration */
        public readonly array $staffEmails = [],
        /** Whether the member sees the signatures under posts. */
        public readonly bool $showSignatures = true,
        /** Who may write on the member's profile: members, followed (the members they follow) or nobody. */
        public readonly string $profilePostsFrom = 'members',
        /** The birthday the member shares, if any. */
        public readonly ?Birthday $birthday = null,
        /**
         * When the member proved they receive mail at their current address (0: not yet).
         * Unlike emailVerifiedAt, never set without proof; mail about the account's
         * security goes only to confirmed addresses.
         */
        public readonly int $emailConfirmedAt = 0,
        /** Whether the language follows the member's browser; $locale is then the one it asked for last. */
        public readonly bool $localeAuto = false,
        /** Whether the time zone follows the member's browser; $timezone is then the one it named last. */
        public readonly bool $timezoneAuto = false,
        /** @var list<string>|null the languages of forums the member's lists show; null: that of the interface */
        public readonly ?array $forumLanguages = null,
        /** Since when notifications by e-mail are held back because the address does not work (0: it does, as far as is known). */
        public readonly int $emailUnreachableAt = 0,
        /** Why it does not work. */
        public readonly ?BounceReason $emailBounce = null,
    ) {
    }

    /** Title shown under the name: custom title, else the group's title. */
    public string $title {
        get => member_title($this->customTitle, $this->groupTitle);
    }

    public bool $hasTwoFactor {
        get => $this->totpEnabledAt > 0;
    }

    /** Whether the member proved they receive mail at their current address. */
    public bool $hasConfirmedEmail {
        get => $this->emailConfirmedAt > 0 && $this->email !== '';
    }

    /**
     * @param array<string, scalar|null> $row users.* plus optional joined columns
     * @param list<int> $secondaryGroupIds
     */
    public static function fromRow(array $row, array $secondaryGroupIds = [], ?PermissionSet $permissions = null): self
    {
        $primary = (int) $row['primary_group_id'];
        return new self(
            id: (int) $row['id'],
            username: (string) $row['username'],
            email: (string) $row['email'],
            passwordHash: (string) $row['password_hash'],
            primaryGroupId: $primary,
            groupIds: array_values(array_unique([$primary, ...$secondaryGroupIds])),
            state: UserState::tryFrom((string) $row['state']) ?? UserState::Disabled,
            isBanned: (bool) $row['is_banned'],
            isStaff: (bool) $row['is_staff'],
            customTitle: (string) $row['custom_title'],
            avatarVersion: (int) $row['avatar_version'],
            about: (string) ($row['about'] ?? ''),
            signature: (string) ($row['signature'] ?? ''),
            signatureHtml: (string) ($row['signature_html'] ?? ''),
            location: (string) $row['location'],
            website: (string) $row['website'],
            timezone: (string) $row['timezone'],
            locale: (string) $row['locale'],
            theme: (string) $row['theme'],
            createdAt: (int) $row['created_at'],
            lastActivityAt: (int) $row['last_activity_at'],
            lastPostAt: (int) $row['last_post_at'],
            forumReadAt: (int) $row['forum_read_at'],
            messageCount: (int) $row['message_count'],
            threadCount: (int) $row['thread_count'],
            reactionScore: (int) $row['reaction_score'],
            alertsUnread: (int) $row['alerts_unread'],
            conversationsUnread: (int) ($row['conversations_unread'] ?? 0),
            emailVerifiedAt: (int) $row['email_verified_at'],
            totpSecret: (string) $row['totp_secret'],
            totpEnabledAt: (int) $row['totp_enabled_at'],
            showOnline: (bool) $row['show_online'],
            autoWatch: (bool) $row['auto_watch'],
            emailOnWatch: (bool) $row['email_on_watch'],
            allowConversations: (bool) $row['allow_conversations'],
            permissionCombinationId: (int) $row['permission_combination_id'],
            styleClass: (string) ($row['group_style'] ?? ''),
            groupTitle: (string) ($row['group_user_title'] ?? ''),
            permissions: $permissions,
            solutionCount: (int) ($row['solution_count'] ?? 0),
            warningPoints: (int) ($row['warning_points'] ?? 0),
            deletionRequestedAt: (int) ($row['deletion_requested_at'] ?? 0),
            termsVersion: (int) ($row['terms_version'] ?? 0),
            privacyVersion: (int) ($row['privacy_version'] ?? 0),
            passkeyHandle: (string) ($row['passkey_handle'] ?? ''),
            alertsOff: array_values(array_filter(explode(',', (string) ($row['alerts_off'] ?? '')))),
            emailFrequency: (string) ($row['email_frequency'] ?? 'instant'),
            digestSentAt: (int) ($row['digest_sent_at'] ?? 0),
            missedEmail: (bool) ($row['missed_email'] ?? false),
            trophyPoints: (int) ($row['trophy_points'] ?? 0),
            signInAlerts: (bool) ($row['sign_in_alerts'] ?? true),
            staffEmails: array_values(array_filter(explode(',', (string) ($row['staff_emails'] ?? '')))),
            showSignatures: (bool) ($row['show_signatures'] ?? true),
            profilePostsFrom: (string) ($row['profile_posts_from'] ?? 'members'),
            birthday: Birthday::fromRow($row),
            emailConfirmedAt: (int) ($row['email_confirmed_at'] ?? 0),
            localeAuto: (bool) ($row['locale_auto'] ?? false),
            timezoneAuto: (bool) ($row['timezone_auto'] ?? false),
            forumLanguages: isset($row['forum_languages']) ? array_values(array_filter(explode(',', (string) $row['forum_languages']))) : null,
            emailUnreachableAt: (int) ($row['email_unreachable_at'] ?? 0),
            emailBounce: BounceReason::tryFrom((string) ($row['email_bounce'] ?? '')),
        );
    }

    /**
     * Whether the member can sign in with a password. Accounts made through a
     * sign-in provider start without one, as do members imported from a forum
     * whose password hashes could not be carried over; both can set one with
     * an e-mailed link.
     */
    public function hasPassword(): bool
    {
        return $this->passwordHash !== '';
    }

    public function acceptedVersion(LegalKind $kind): int
    {
        return match ($kind) {
            LegalKind::Terms => $this->termsVersion,
            LegalKind::Privacy => $this->privacyVersion,
        };
    }

    public function summary(): UserSummary
    {
        return new UserSummary($this->id, $this->username, $this->avatarVersion, $this->styleClass);
    }
}
